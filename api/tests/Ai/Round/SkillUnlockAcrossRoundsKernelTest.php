<?php

declare(strict_types=1);

/*
 * This file is part of the Ada application.
 *
 * (c) Loïc Sapone <loic@sapone.fr>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace App\Tests\Ai\Round;

use App\Ai\Debug\PromptBudgetReporter;
use App\Ai\Platform\RoutingPlatform;
use App\Ai\Round\Round;
use App\Ai\Round\RoundAwarePlatform;
use App\Ai\Round\SkillScopedToolRoundProcessor;
use App\Ai\Round\ToolGatingRoundProcessor;
use App\Tool\Skill\SkillCatalog;
use Psr\Container\ContainerInterface;
use Symfony\AI\Platform\Message\Message;
use Symfony\AI\Platform\Message\MessageBag;
use Symfony\AI\Platform\Result\ToolCall;
use Symfony\AI\Platform\Tool\Tool;
use Symfony\AI\Platform\TraceablePlatform;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * The regression this whole migration exists to prevent: ai-agent 0.13 removed the re-entrance
 * that used to run the input-processor chain on every tool round-trip for free (see
 * RoundAwarePlatform's docblock), and a scheduled task — no next turn to retry on — would fail
 * outright the moment it touched a gated skill if the replacement seam were wired up wrong.
 *
 * Wires the real container's round processors (not hand-built ones — a container-drift regression
 * must fail here too) and drives two simulated rounds by hand, since a real network call is out of
 * scope for a unit-level container test.
 */
final class SkillUnlockAcrossRoundsKernelTest extends KernelTestCase
{
    /**
     * ai-bundle's own DebugCompilerPass decorates every 'ai.platform' tag with TraceablePlatform
     * (kernel.debug only, priority -1024 — lower than RoundAwarePlatform's default 0, so it wraps
     * *outside* RoundAwarePlatform: TraceablePlatform -> RoundAwarePlatform -> raw Platform).
     * KernelTestCase boots with debug=true, so that outer layer is expected here too. Reflection
     * is the only way to see through it: the runtime test container exposes get(), not the
     * ContainerBuilder-level introspection TagDecoratorsTest uses on a hand-built one.
     */
    public function testEveryTaggedPlatformIsDecoratedWithRoundAwarePlatform(): void
    {
        self::bootKernel();

        // the one platform the container knows: it routes to the provider of the tier at call time
        $platform = self::getContainer()->get(RoutingPlatform::class);
        self::assertInstanceOf(TraceablePlatform::class, $platform);

        $inner = (new \ReflectionProperty(TraceablePlatform::class, 'platform'))->getValue($platform);
        self::assertInstanceOf(RoundAwarePlatform::class, $inner);
    }

    public function testASkillReadDuringRoundOneUnlocksItsToolOnlyFromRoundTwo(): void
    {
        self::bootKernel();
        $container = self::getContainer();

        /** @var SkillCatalog $catalog */
        $catalog = $container->get(SkillCatalog::class);
        /** @var PromptBudgetReporter $reporter */
        $reporter = $container->get(PromptBudgetReporter::class);

        $claimed = [];
        foreach ($catalog->all() as $skill) {
            foreach ($skill['tools'] as $toolName) {
                $claimed[$toolName] = $skill['skill_id'];
            }
        }
        self::assertNotEmpty($claimed, 'no skill claims any tool — the scenario this test drives is untested');

        // a real, container-registered Tool — its ToolMetadata (disclosure: SKILL) is what
        // actually drives the gating; a hand-built Tool with no metadata would fall back to
        // ToolMetadata::fallback(), which is open on disclosure and would gate nothing
        $tool = null;
        foreach ($reporter->allTools() as $candidate) {
            if (isset($claimed[$candidate->getName()])) {
                $tool = $candidate;

                break;
            }
        }
        self::assertNotNull($tool, 'the claimed tool must still be registered as an ai.tool');
        $skillId = $claimed[$tool->getName()];

        // round 1: nothing read yet
        $roundOne = new Round('gpt', new MessageBag(Message::forSystem('.')), ['tools' => [$tool]]);
        $this->runRoundProcessors($container, $roundOne);
        self::assertSame([], $roundOne->getOptions()['tools'], 'a gated tool must not be exposed before its skill is read');

        // round 2: the model called skill_read for it in round 1, so its result is now in the bag
        $bag = new MessageBag(
            Message::forSystem('.'),
            Message::ofToolCall(new ToolCall('call_1', 'skill_read', ['skill_id' => $skillId]), 'Skill body.'),
        );
        $roundTwo = new Round('gpt', $bag, ['tools' => [$tool]]);
        $this->runRoundProcessors($container, $roundTwo);

        $names = array_map(static fn (Tool $t): string => $t->getName(), $roundTwo->getOptions()['tools']);
        self::assertSame([$tool->getName()], $names, 'the tool its own skill claims must be exposed once that skill was read');
    }

    private function runRoundProcessors(ContainerInterface $container, Round $round): void
    {
        // every processor that touches $options['tools'], in priority order (-60 then -62) —
        // fetched from the container, not hand-built, so a wiring drift fails here too
        foreach ([ToolGatingRoundProcessor::class, SkillScopedToolRoundProcessor::class] as $class) {
            $container->get($class)->process($round);
        }
    }
}

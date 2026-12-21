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

namespace App\Tests\Ai\Subagent;

use App\Ai\InputProcessor\SubagentContextInputProcessor;
use App\Ai\Round\SubagentToolFilterRoundProcessor;
use App\Ai\Subagent\SubagentRunner;
use App\EventListener\SubagentUsageListener;
use App\Tool\Delegate\DelegateTaskTool;
use App\Tool\Skill\SkillCatalog;
use App\Tool\Support\ToolMetadata;
use App\Tool\Support\ToolMetadataRegistry;
use Symfony\AI\Platform\Event\ResultConvertedEvent;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;

/**
 * The delegation pieces have to be wired by convention alone (#[AsTool], #[AsInputProcessor],
 * #[AsRoundProcessor], the skills glob, the ADA_SUBAGENT_* env defaults) — a real kernel boot is
 * the only thing that proves it.
 */
final class DelegationKernelSmokeTest extends KernelTestCase
{
    public function testTheDelegateToolIsRegisteredWithItsActivity(): void
    {
        self::bootKernel();

        $container = self::getContainer();

        self::assertInstanceOf(DelegateTaskTool::class, $container->get(DelegateTaskTool::class));
        self::assertInstanceOf(SubagentRunner::class, $container->get(SubagentRunner::class));

        /** @var ToolMetadataRegistry $activities */
        $activities = $container->get(ToolMetadataRegistry::class);

        // the registry is fed from the ai.tool tags, so a declared activity proves the tool
        // reached the toolbox under that exact name
        $activity = $activities->forTool('delegate_task');
        self::assertSame('tool.activity.delegate_task', $activity->label);
        self::assertSame('lucide:workflow', $activity->icon);
    }

    public function testTheDelegateToolIsAlwaysOnWithNoSkillAndNeverInASharedThread(): void
    {
        self::bootKernel();

        /** @var SkillCatalog $catalog */
        $catalog = self::getContainer()->get(SkillCatalog::class);

        self::assertNotContains('delegate', array_column($catalog->all(), 'skill_id'));

        /** @var ToolMetadataRegistry $activities */
        $activities = self::getContainer()->get(ToolMetadataRegistry::class);
        $metadata = $activities->forTool('delegate_task');

        self::assertTrue($metadata->disclosure->isAlwaysOn());
        self::assertSame(ToolMetadata::UNSHARED, $metadata->surfaces);
        self::assertFalse($metadata->allowsSubagent());
    }

    public function testTheSubagentInputProcessorsAreWired(): void
    {
        self::bootKernel();

        $container = self::getContainer();

        // resolving these also proves the ADA_SUBAGENT_* env defaults exist (the filter takes
        // %env(int:ada:ADA_SUBAGENT_MAX_TOOL_CALLS)% as a constructor argument)
        self::assertInstanceOf(SubagentToolFilterRoundProcessor::class, $container->get(SubagentToolFilterRoundProcessor::class));
        self::assertInstanceOf(SubagentContextInputProcessor::class, $container->get(SubagentContextInputProcessor::class));
    }

    public function testTheUsageListenerIsSubscribedToThePlatformEvent(): void
    {
        self::bootKernel();

        /** @var EventDispatcherInterface $dispatcher */
        $dispatcher = self::getContainer()->get('event_dispatcher');

        $subscribed = false;
        foreach ($dispatcher->getListeners(ResultConvertedEvent::class) as $listener) {
            $target = \is_array($listener) ? $listener[0] : $listener;
            if ($target instanceof SubagentUsageListener) {
                $subscribed = true;
                break;
            }
        }

        self::assertTrue($subscribed, 'SubagentUsageListener must be subscribed to the platform ResultConvertedEvent.');
    }
}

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

namespace App\Tests\Tool\Support;

use App\DependencyInjection\Compiler\ToolMetadataPass;
use App\Enum\ConversationSurface;
use App\Enum\PolicyDecision;
use App\Enum\ToolDisclosure;
use App\Tool\Support\ToolMetadata;
use App\Tool\Support\ToolMetadataRegistry;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\AI\Agent\Toolbox\Attribute\AsTool;
use Symfony\AI\Platform\Tool\ExecutionReference;
use Symfony\AI\Platform\Tool\Tool;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;

final class ToolMetadataTest extends TestCase
{
    /**
     * Runs the compiler pass over a container holding the given tool classes and returns the
     * registry it builds — including the toArray()/fromArray() round-trip the container forces.
     *
     * @param array<class-string, list<string>> $tools class => the tool names it declares
     */
    private static function registryFor(array $tools): ToolMetadataRegistry
    {
        $container = new ContainerBuilder();
        $container->setDefinition(ToolMetadataRegistry::class, new Definition(ToolMetadataRegistry::class));

        foreach ($tools as $class => $names) {
            $definition = new Definition($class);
            foreach ($names as $name) {
                $definition->addTag('ai.tool', ['name' => $name]);
            }
            $container->setDefinition($class, $definition);
        }

        new ToolMetadataPass()->process($container);

        /** @var array<string, array{label: string, icon: string, approval: string, disclosure: string, surfaces: list<string>, sticky: bool, subagent: bool|null, bulkRead: bool, temporary: bool, capability: string|null}> $metadata */
        $metadata = $container->getDefinition(ToolMetadataRegistry::class)->getArgument('$metadata');

        return new ToolMetadataRegistry($metadata);
    }

    public function testEachToolOfAClassCarriesItsOwnMetadata(): void
    {
        $registry = self::registryFor([FakeMultiTool::class => ['fake_list', 'fake_send']]);

        self::assertSame('tool.activity.fake_check', $registry->forTool('fake_list')->label);
        self::assertSame(PolicyDecision::ALLOW, $registry->forTool('fake_list')->approval);

        self::assertSame('tool.activity.fake_send', $registry->forTool('fake_send')->label);
        self::assertSame('lucide:send', $registry->forTool('fake_send')->icon);
        self::assertSame(PolicyDecision::ASK_USER, $registry->forTool('fake_send')->approval);
    }

    /**
     * The point of the container round-trip: enums and the nullable bool must survive
     * toArray() → dump → fromArray(), or the registry would silently answer something else.
     */
    public function testTheContainerRoundTripPreservesEveryField(): void
    {
        $metadata = self::registryFor([FakeMultiTool::class => ['fake_send']])->forTool('fake_send');

        self::assertSame(PolicyDecision::ASK_USER, $metadata->approval);
        self::assertSame(ToolDisclosure::SKILL, $metadata->disclosure);
        self::assertTrue($metadata->sticky);
        self::assertFalse($metadata->subagent);
    }

    public function testAToolDeclaringNoMetadataFallsBackClosed(): void
    {
        $metadata = self::registryFor([FakeBareTool::class => ['fake_bare']])->forTool('fake_bare');

        self::assertSame('tool.activity.default', $metadata->label);
        self::assertSame('lucide:wrench', $metadata->icon);
        // closed on approval, open on disclosure — a tool no skill claims must stay reachable
        self::assertSame(PolicyDecision::ASK_USER, $metadata->approval);
        self::assertSame(ToolDisclosure::ALWAYS, $metadata->disclosure);
        self::assertFalse($metadata->allowsSubagent());
    }

    public function testUnregisteredToolFallsBackToo(): void
    {
        self::assertSame('tool.activity.default', self::registryFor([])->forTool('something_unmapped')->label);
    }

    public function testSyntheticActivitiesAreResolvedWithoutAnyTool(): void
    {
        // AssistantStreamer emits this one itself; they have no #[AsTool] to hang metadata on
        $registry = self::registryFor([]);

        self::assertSame('tool.activity.reasoning', $registry->forTool('reasoning')->label);
        self::assertSame('lucide:sparkles', $registry->forTool('reasoning')->icon);
    }

    public function testFromToolReadsTheDeclaredMetadata(): void
    {
        $declared = new ToolMetadata('tool.activity.x', 'lucide:x', PolicyDecision::DENY, ToolDisclosure::SKILL, ToolMetadata::WEB_ONLY);
        $tool = new Tool(new ExecutionReference(\stdClass::class), 'x', 'description', null, [ToolMetadata::KEY => $declared]);

        self::assertSame($declared, ToolMetadata::fromTool($tool));
    }

    public function testItSurvivesTheContainerDump(): void
    {
        $metadata = new ToolMetadata('tool.activity.x', 'lucide:x', PolicyDecision::ALLOW, ToolDisclosure::ALWAYS, ToolMetadata::EVERYWHERE, sticky: true, bulkRead: true);

        self::assertEquals($metadata, ToolMetadata::fromArray($metadata->toArray()));
        self::assertTrue(ToolMetadata::fromArray($metadata->toArray())->bulkRead);
        self::assertTrue($metadata->isOn(ConversationSurface::CLI));
        self::assertFalse((new ToolMetadata('l', 'lucide:x', PolicyDecision::ALLOW, ToolDisclosure::ALWAYS, ToolMetadata::WEB_ONLY))->isOn(ConversationSurface::CLI));
    }

    public function testAnUndeclaredToolIsNeverOnTheCli(): void
    {
        self::assertFalse(ToolMetadata::fallback()->isOn(ConversationSurface::CLI));
    }

    public function testFromToolFallsBackWhenTheKeyIsAbsent(): void
    {
        $tool = new Tool(new ExecutionReference(\stdClass::class), 'x', 'description');

        self::assertSame(PolicyDecision::ASK_USER, ToolMetadata::fromTool($tool)->approval);
    }

    /**
     * @return iterable<string, array{PolicyDecision, bool|null, bool}>
     */
    public static function subagentCases(): iterable
    {
        yield 'allowed by default when no approval is needed' => [PolicyDecision::ALLOW, null, true];
        yield 'denied by default when approval is needed' => [PolicyDecision::ASK_USER, null, false];
        // memory_save / notify_user: no approval, but their side effects belong to the main turn
        yield 'opted out explicitly' => [PolicyDecision::ALLOW, false, false];
    }

    #[DataProvider('subagentCases')]
    public function testSubagentIsDerivedFromApprovalUnlessDeclared(PolicyDecision $approval, ?bool $subagent, bool $expected): void
    {
        $metadata = new ToolMetadata('l', 'lucide:i', $approval, ToolDisclosure::ALWAYS, ToolMetadata::WEB_ONLY, subagent: $subagent);

        self::assertSame($expected, $metadata->allowsSubagent());
    }
}

#[AsTool('fake_list', description: 'List things.', method: 'list',
    metadata: [ToolMetadata::KEY => new ToolMetadata('tool.activity.fake_check', 'lucide:beaker', PolicyDecision::ALLOW, ToolDisclosure::ALWAYS, ToolMetadata::WEB_ONLY)])]
#[AsTool('fake_send', description: 'Send a thing.', method: 'send',
    metadata: [ToolMetadata::KEY => new ToolMetadata('tool.activity.fake_send', 'lucide:send', PolicyDecision::ASK_USER, ToolDisclosure::SKILL, ToolMetadata::WEB_ONLY, sticky: true, subagent: false)])]
final class FakeMultiTool
{
}

#[AsTool('fake_bare', description: 'A tool with no declared metadata.')]
final class FakeBareTool
{
}

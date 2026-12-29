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

use App\Ai\ConversationContext;
use App\Ai\Round\Round;
use App\Ai\Round\SubagentToolFilterRoundProcessor;
use App\Ai\Streaming\ChatCancellation;
use App\Ai\Subagent\SubagentCancelledException;
use App\Ai\Subagent\SubagentScope;
use App\Entity\Conversation;
use App\Enum\ConversationSurface;
use App\Enum\PolicyDecision;
use App\Enum\ToolDisclosure;
use App\Tool\Support\ToolMetadata;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\AI\Platform\Message\MessageBag;
use Symfony\AI\Platform\Tool\ExecutionReference;
use Symfony\AI\Platform\Tool\Tool;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Clock\MockClock;

final class SubagentToolFilterRoundProcessorTest extends TestCase
{
    private const int CONVERSATION_ID = 42;

    public function testNothingHappensOutsideADelegatedSubTask(): void
    {
        $scope = new SubagentScope();
        $processor = $this->makeProcessor($scope);

        $tools = [$this->tool('schedule_delete'), $this->tool('web_fetch')];
        $round = new Round('gpt', new MessageBag(), ['tools' => $tools]);

        $processor->process($round);

        self::assertSame($tools, $round->getOptions()['tools']);
    }

    public function testMutatingAndSideEffectToolsAreRemoved(): void
    {
        $scope = new SubagentScope();
        $scope->enter();
        $processor = $this->makeProcessor($scope);

        $readOnly = $this->tool('web_fetch');
        $skill = $this->tool('skill_read');
        $round = new Round('gpt', new MessageBag(), ['tools' => [
            $this->tool('schedule_delete'),
            $readOnly,
            $this->tool('schedule_create'),
            $this->tool('memory_save'),
            $this->tool('notify_user'),
            $this->tool('delegate_task'),
            $skill,
        ]]);

        $processor->process($round);

        self::assertSame([$readOnly, $skill], $round->getOptions()['tools']);
    }

    /**
     * Execution\Runner calls PlatformInterface::invoke() — and so RoundAwarePlatform's chain —
     * once per tool round-trip, with the full toolset each time, so the filter has to hold
     * across rounds.
     */
    public function testTheFilterIsReappliedOnEveryToolRoundTrip(): void
    {
        $scope = new SubagentScope();
        $scope->enter();
        $processor = $this->makeProcessor($scope);

        for ($i = 0; $i < 3; ++$i) {
            $round = new Round('gpt', new MessageBag(), ['tools' => [$this->tool('schedule_delete'), $this->tool('web_fetch')]]);
            $processor->process($round);

            $names = array_map(static fn (Tool $t): string => $t->getName(), $round->getOptions()['tools']);
            self::assertSame(['web_fetch'], $names);
        }
    }

    public function testToolsAreUnsetRatherThanEmptiedWhenEverythingIsFiltered(): void
    {
        $scope = new SubagentScope();
        $scope->enter();
        $processor = $this->makeProcessor($scope);

        $round = new Round('gpt', new MessageBag(), ['tools' => [$this->tool('schedule_delete')], 'tool_choice' => 'auto']);

        $processor->process($round);

        // never [] — the generic ModelClient serializes call options straight into the body
        self::assertArrayNotHasKey('tools', $round->getOptions());
        self::assertArrayNotHasKey('tool_choice', $round->getOptions());
    }

    public function testToolsAreStrippedOnceTheIterationBudgetIsSpent(): void
    {
        $scope = new SubagentScope();
        $scope->enter();
        $processor = $this->makeProcessor($scope, maxToolCalls: 2);

        // iterations 1 and 2 may still call a tool
        foreach ([1, 2] as $iteration) {
            $round = new Round('gpt', new MessageBag(), ['tools' => [$this->tool('web_fetch')]]);
            $processor->process($round);
            self::assertArrayHasKey('tools', $round->getOptions(), \sprintf('iteration %d', $iteration));
        }

        // the third completion has to answer from what it already gathered
        $round = new Round('gpt', new MessageBag(), ['tools' => [$this->tool('web_fetch')]]);
        $processor->process($round);

        self::assertArrayNotHasKey('tools', $round->getOptions());
    }

    public function testASubTaskOfATerminalHasItsOwnLargerBudget(): void
    {
        $scope = new SubagentScope();
        $scope->enter();
        $processor = $this->makeProcessor($scope, maxToolCalls: 2, terminal: true, deviceMaxToolCalls: 4);

        foreach ([1, 2, 3, 4] as $iteration) {
            $round = new Round('gpt', new MessageBag(), ['tools' => [$this->tool('web_fetch')]]);
            $processor->process($round);
            self::assertArrayHasKey('tools', $round->getOptions(), \sprintf('iteration %d', $iteration));
        }

        $round = new Round('gpt', new MessageBag(), ['tools' => [$this->tool('web_fetch')]]);
        $processor->process($round);

        self::assertArrayNotHasKey('tools', $round->getOptions());
    }

    public function testTheIterationBudgetRestartsOnTheNextDelegation(): void
    {
        $scope = new SubagentScope();
        $processor = $this->makeProcessor($scope, maxToolCalls: 1);

        foreach ([1, 2] as $delegation) {
            $scope->enter();

            $round = new Round('gpt', new MessageBag(), ['tools' => [$this->tool('web_fetch')]]);
            $processor->process($round);
            self::assertArrayHasKey('tools', $round->getOptions(), \sprintf('delegation %d', $delegation));

            $scope->leave();
        }
    }

    /**
     * Rounds bound rounds, not time — and it is the turn, not the delegation, that has to fit
     * inside the transport's redelivery timeout.
     */
    public function testToolsAreStrippedOnceTheTurnDeadlineIsSpent(): void
    {
        $clock = new MockClock();
        $scope = new SubagentScope($clock, maxDuration: 60.0);
        $scope->registerDelegation();
        $scope->enter();

        $processor = $this->makeProcessor($scope, maxToolCalls: 99);

        $round = new Round('gpt', new MessageBag(), ['tools' => [$this->tool('web_fetch')]]);
        $processor->process($round);
        self::assertArrayHasKey('tools', $round->getOptions());

        $clock->sleep(61);

        $round = new Round('gpt', new MessageBag(), ['tools' => [$this->tool('web_fetch')]]);
        $processor->process($round);
        self::assertArrayNotHasKey('tools', $round->getOptions());
    }

    public function testTheDeadlineDoesNotRunBeforeTheFirstDelegation(): void
    {
        $clock = new MockClock();
        $scope = new SubagentScope($clock, maxDuration: 60.0);
        $scope->enter();

        $clock->sleep(3600);

        $round = new Round('gpt', new MessageBag(), ['tools' => [$this->tool('web_fetch')]]);
        $this->makeProcessor($scope)->process($round);

        self::assertArrayHasKey('tools', $round->getOptions());
    }

    public function testAZeroDeadlineDisablesTheClockBudget(): void
    {
        $clock = new MockClock();
        $scope = new SubagentScope($clock, maxDuration: 0.0);
        $scope->registerDelegation();
        $scope->enter();

        $clock->sleep(86400);

        $round = new Round('gpt', new MessageBag(), ['tools' => [$this->tool('web_fetch')]]);
        $this->makeProcessor($scope)->process($round);

        self::assertArrayHasKey('tools', $round->getOptions());
    }

    public function testAPendingStopRequestCancelsTheSubTask(): void
    {
        $scope = new SubagentScope();
        $scope->enter();

        $cancellation = new ChatCancellation(new ArrayAdapter());
        $cancellation->request(self::CONVERSATION_ID);

        $processor = $this->makeProcessor($scope, cancellation: $cancellation);
        $round = new Round('gpt', new MessageBag(), ['tools' => [$this->tool('web_fetch')]]);

        $this->expectException(SubagentCancelledException::class);

        $processor->process($round);
    }

    private function makeProcessor(SubagentScope $scope, int $maxToolCalls = 5, ?ChatCancellation $cancellation = null, bool $terminal = false, int $deviceMaxToolCalls = 30): SubagentToolFilterRoundProcessor
    {
        $conversation = new Conversation();
        if ($terminal) {
            $conversation->setSurface(ConversationSurface::CLI);
        }
        (new \ReflectionProperty(Conversation::class, 'id'))->setValue($conversation, self::CONVERSATION_ID);

        $context = new ConversationContext();
        $context->set($conversation);

        return new SubagentToolFilterRoundProcessor(
            $scope,
            $context,
            $cancellation ?? new ChatCancellation(new ArrayAdapter()),
            new NullLogger(),
            $maxToolCalls,
            $deviceMaxToolCalls,
        );
    }

    /**
     * Mirrors what the real tools declare: read-only ones allow a sub-agent, the ones needing
     * approval do not, and the three side effects that need no approval opt out explicitly.
     */
    private function tool(string $name): Tool
    {
        $approval = \in_array($name, ['schedule_delete', 'schedule_create'], true)
            ? PolicyDecision::ASK_USER
            : PolicyDecision::ALLOW;
        $subagent = \in_array($name, ['delegate_task', 'memory_save', 'notify_user'], true) ? false : null;

        $metadata = new ToolMetadata('l', 'lucide:i', $approval, ToolDisclosure::ALWAYS, ToolMetadata::WEB_ONLY, subagent: $subagent);

        return new Tool(new ExecutionReference(\stdClass::class), $name, 'description', null, [ToolMetadata::KEY => $metadata]);
    }

    /**
     * A third-party tool that declares nothing is withheld: the fallback is closed on approval,
     * from which allowsSubagent() derives.
     */
    public function testAToolDeclaringNoMetadataIsWithheld(): void
    {
        $scope = new SubagentScope();
        $scope->enter();

        $undeclared = new Tool(new ExecutionReference(\stdClass::class), 'acme_status', 'description');
        $round = new Round('gpt', new MessageBag(), ['tools' => [$undeclared, $this->tool('web_fetch')]]);

        $this->makeProcessor($scope)->process($round);

        $names = array_map(static fn (Tool $t): string => $t->getName(), $round->getOptions()['tools']);
        self::assertSame(['web_fetch'], $names);
    }
}

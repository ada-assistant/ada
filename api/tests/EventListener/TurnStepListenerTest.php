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

namespace App\Tests\EventListener;

use App\Ai\Streaming\RunningTurnStore;
use App\Ai\Streaming\StepDetailSummarizer;
use App\Ai\Streaming\TurnStepCollector;
use App\Ai\Subagent\SubagentScope;
use App\EventListener\TurnStepListener;
use App\Mercure\ConversationEventPublisher;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Symfony\AI\Agent\Toolbox\Event\ToolCallArgumentsResolved;
use Symfony\AI\Agent\Toolbox\Event\ToolCallFailed;
use Symfony\AI\Agent\Toolbox\Event\ToolCallSucceeded;
use Symfony\AI\Agent\Toolbox\ToolResult;
use Symfony\AI\Platform\Result\ToolCall;
use Symfony\AI\Platform\Tool\ExecutionReference;
use Symfony\AI\Platform\Tool\Tool;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Clock\MockClock;

final class TurnStepListenerTest extends TestCase
{
    private TurnStepCollector $collector;
    private MockObject&ConversationEventPublisher $publisher;
    private TurnStepListener $listener;
    private SubagentScope $subagentScope;
    private RunningTurnStore $runningTurns;

    protected function setUp(): void
    {
        $this->collector = new TurnStepCollector(new MockClock());
        $this->publisher = $this->createMock(ConversationEventPublisher::class);
        $this->listener = new TurnStepListener($this->collector, new StepDetailSummarizer(), $this->publisher, $this->subagentScope = new SubagentScope(), $this->runningTurns = new RunningTurnStore(new ArrayAdapter()));
    }

    private static function tool(string $name): Tool
    {
        return new Tool(new ExecutionReference(\stdClass::class), $name, 'A test tool');
    }

    public function testAResolvedCallOpensAStepAndPublishesTheList(): void
    {
        $this->collector->begin(7, 42, '42-0');
        $published = [];
        $this->publisher->expects($this->once())->method('publishSteps')->willReturnCallback(
            static function (int $u, int $c, string $s, array $steps) use (&$published): void {
                $published = [$u, $c, $s, $steps];
            },
        );

        $this->listener->onResolved(new ToolCallArgumentsResolved(new \stdClass(), self::tool('web_search'), ['query' => 'ada']));

        self::assertSame([7, 42, '42-0'], \array_slice($published, 0, 3));
        self::assertSame('web_search', $published[3][0]['tool']);
        self::assertSame('“ada”', $published[3][0]['detail']);
        self::assertNull($published[3][0]['ended_at']);
    }

    public function testTheStepCarriesWhatTheToolWasGiven(): void
    {
        $this->collector->begin(7, 42, '42-0');

        $this->listener->onResolved(new ToolCallArgumentsResolved(new \stdClass(), self::tool('memory_save'), ['content' => 'Possède une Seat Ateca']));

        $step = $this->collector->steps()[0];
        self::assertSame('“Possède une Seat Ateca”', $step['detail']);
        self::assertSame([['name' => 'content', 'value' => 'Possède une Seat Ateca']], $step['arguments'] ?? null);
    }

    public function testTheRunningTurnIsKeptForAClientThatReloads(): void
    {
        $this->collector->begin(7, 42, '42-0');

        $this->listener->onResolved(new ToolCallArgumentsResolved(new \stdClass(), self::tool('web_search'), []));

        $running = $this->runningTurns->get(42);
        self::assertNotNull($running);
        self::assertSame('42-0', $running['stream_id']);
        self::assertSame(['web_search'], array_column($running['steps'], 'tool'));
        self::assertSame([null], array_column($running['steps'], 'ended_at'));

        $this->listener->onSucceeded(new ToolCallSucceeded(new \stdClass(), self::tool('web_search'), [], new ToolResult(new ToolCall('1', 'web_search'), 'ok')));

        self::assertSame([true], array_column($this->runningTurns->get(42)['steps'] ?? [], 'ok'));
    }

    public function testSuccessAndFailureCloseTheStep(): void
    {
        $this->collector->begin(7, 42, '42-0');
        $this->publisher->expects($this->exactly(4))->method('publishSteps');

        $this->listener->onResolved(new ToolCallArgumentsResolved(new \stdClass(), self::tool('a'), []));
        $this->listener->onSucceeded(new ToolCallSucceeded(new \stdClass(), self::tool('a'), [], new ToolResult(new ToolCall('1', 'a'), 'ok')));
        $this->listener->onResolved(new ToolCallArgumentsResolved(new \stdClass(), self::tool('b'), []));
        $this->listener->onFailed(new ToolCallFailed(new \stdClass(), self::tool('b'), [], new \RuntimeException('boom')));

        self::assertSame([true, false], array_column($this->collector->steps(), 'ok'));
    }

    public function testACallMadeInsideASubTaskGoesUnderTheDelegation(): void
    {
        $this->collector->begin(7, 42, '42-0');
        $this->publisher->expects($this->exactly(4))->method('publishSteps');

        $this->listener->onResolved(new ToolCallArgumentsResolved(new \stdClass(), self::tool('delegate_task'), []));
        $this->subagentScope->enter();
        $this->listener->onResolved(new ToolCallArgumentsResolved(new \stdClass(), self::tool('web_fetch'), []));
        $this->listener->onSucceeded(new ToolCallSucceeded(new \stdClass(), self::tool('web_fetch'), [], new ToolResult(new ToolCall('1', 'web_fetch'), 'ok')));
        $this->subagentScope->leave();
        $this->listener->onSucceeded(new ToolCallSucceeded(new \stdClass(), self::tool('delegate_task'), [], new ToolResult(new ToolCall('2', 'delegate_task'), 'report')));

        $steps = $this->collector->steps();
        self::assertCount(1, $steps);
        self::assertTrue($steps[0]['ok']);
        self::assertSame(['web_fetch'], array_column($steps[0]['children'] ?? [], 'tool'));
        self::assertSame([true], array_column($steps[0]['children'] ?? [], 'ok'));
    }

    public function testNothingHappensOutsideATurn(): void
    {
        $this->publisher->expects($this->never())->method('publishSteps');

        $this->listener->onResolved(new ToolCallArgumentsResolved(new \stdClass(), self::tool('a'), []));
        $this->listener->onSucceeded(new ToolCallSucceeded(new \stdClass(), self::tool('a'), [], new ToolResult(new ToolCall('1', 'a'), 'ok')));
        $this->listener->onFailed(new ToolCallFailed(new \stdClass(), self::tool('a'), [], new \RuntimeException('boom')));

        self::assertSame([], $this->collector->steps());
    }
}

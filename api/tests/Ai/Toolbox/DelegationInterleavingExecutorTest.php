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

namespace App\Tests\Ai\Toolbox;

use App\Ai\Streaming\TurnStepCollector;
use App\Ai\Subagent\DelegationSlot;
use App\Ai\Subagent\SubagentScope;
use App\Ai\Subagent\SubagentUsageCollector;
use App\Ai\Toolbox\DelegationInterleavingExecutor;
use PHPUnit\Framework\TestCase;
use Symfony\AI\Agent\Toolbox\ToolboxInterface;
use Symfony\AI\Agent\Toolbox\ToolResult;
use Symfony\AI\Platform\Result\ToolCall;
use Symfony\Component\Clock\MockClock;

final class DelegationInterleavingExecutorTest extends TestCase
{
    public function testSeveralDelegationsOfARoundAdvanceInTurnAndAnswerInTheOrderAsked(): void
    {
        $slot = new DelegationSlot();
        $log = [];
        $executor = new DelegationInterleavingExecutor($this->toolbox(static function (ToolCall $call) use ($slot, &$log): string {
            $log[] = $call->getId().':start';
            if ('delegate_task' === $call->getName()) {
                foreach (range(1, (int) $call->getArguments()['waits']) as $wait) {
                    \Fiber::suspend();
                    $log[] = $call->getId().':'.$wait.'@'.$slot->current();
                }
            }

            return 'done '.$call->getId();
        }), $slot);

        $results = $this->drive($executor, [
            new ToolCall('a', 'delegate_task', ['waits' => 2]),
            new ToolCall('b', 'fs_read', []),
            new ToolCall('c', 'delegate_task', ['waits' => 1]),
        ]);

        self::assertSame(['done a', 'done b', 'done c'], array_map(static fn (ToolResult $result): mixed => $result->getResult(), $results));
        self::assertSame(['a:start', 'b:start', 'c:start', 'a:1@0', 'c:1@2', 'a:2@0'], $log);
        self::assertNull($slot->current());
    }

    public function testOneDelegationOrACallMadeInsideOneTakesTheOrdinaryPath(): void
    {
        $slot = new DelegationSlot();
        $inFiber = [];
        $executor = new DelegationInterleavingExecutor($this->toolbox(static function (ToolCall $call) use (&$inFiber): string {
            $inFiber[] = null !== \Fiber::getCurrent();

            return 'done';
        }), $slot);

        $this->drive($executor, [new ToolCall('a', 'delegate_task', []), new ToolCall('b', 'fs_read', [])]);
        // a sub-task's own round: it runs inside a delegation, nothing of it is put in a fiber again
        $slot->during(1, fn () => $this->drive($executor, [new ToolCall('c', 'delegate_task', []), new ToolCall('d', 'delegate_task', [])]));

        self::assertSame([false, false, false, false], $inFiber);
    }

    public function testEachDelegationKeepsItsOwnScopeUsageAndStep(): void
    {
        $slot = new DelegationSlot();
        $scope = new SubagentScope(slot: $slot);
        $usage = new SubagentUsageCollector($slot);
        $steps = new TurnStepCollector(new MockClock(), $slot);
        $steps->begin(1, 1, 's');
        $seen = [];
        $executor = new DelegationInterleavingExecutor($this->toolbox(static function (ToolCall $call) use ($scope, $usage, $steps, &$seen): string {
            $id = $call->getId();
            $steps->open('delegate_task', $id);
            self::assertFalse($scope->isActive(), 'the other delegation, already open, is not this one');
            $usage->reset();
            $scope->enter();
            \Fiber::suspend();

            $steps->open('fs_read', 'file of '.$id, true);
            $usage->add('a' === $id ? 100 : 7, 1);
            $seen[$id][] = $scope->nextIteration();
            \Fiber::suspend();

            $steps->close(true, true);
            $seen[$id][] = $scope->nextIteration();
            $seen[$id][] = $usage->drain()[0];
            $scope->leave();
            $steps->close(true);

            return $id;
        }), $slot);

        $this->drive($executor, [new ToolCall('a', 'delegate_task', []), new ToolCall('b', 'delegate_task', [])]);

        self::assertSame(['a' => [1, 2, 100], 'b' => [1, 2, 7]], $seen);
        self::assertFalse($scope->isActive());
        $recorded = $steps->steps();
        self::assertSame(['a', 'b'], array_column($recorded, 'detail'));
        self::assertSame(['file of a'], array_column($recorded[0]['children'] ?? [], 'detail'));
        self::assertSame(['file of b'], array_column($recorded[1]['children'] ?? [], 'detail'));
        foreach ($recorded as $step) {
            self::assertNotNull($step['ended_at']);
            self::assertNotNull($step['children'][0]['ended_at']);
        }
    }

    /**
     * @param list<ToolCall> $calls
     *
     * @return list<ToolResult>
     */
    private function drive(DelegationInterleavingExecutor $executor, array $calls): array
    {
        $generator = $executor->execute($calls);
        foreach ($generator as $update) {
            // the progress updates are the stream's business
        }

        return array_values($generator->getReturn());
    }

    /**
     * @param \Closure(ToolCall): string $execute
     */
    private function toolbox(\Closure $execute): ToolboxInterface
    {
        return new class($execute) implements ToolboxInterface {
            public function __construct(private readonly \Closure $execute)
            {
            }

            public function getTools(): array
            {
                return [];
            }

            public function execute(ToolCall $toolCall): ToolResult
            {
                return new ToolResult($toolCall, ($this->execute)($toolCall));
            }
        };
    }
}

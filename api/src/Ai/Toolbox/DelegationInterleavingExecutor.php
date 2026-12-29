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

namespace App\Ai\Toolbox;

use App\Ai\AgentFactory;
use App\Ai\Subagent\DelegationSlot;
use Symfony\AI\Agent\Execution\Update\Progress;
use Symfony\AI\Agent\Execution\UpdateInterface;
use Symfony\AI\Agent\Toolbox\ToolboxInterface;
use Symfony\AI\Agent\Toolbox\ToolExecutorInterface;
use Symfony\AI\Agent\Toolbox\ToolResult;
use Symfony\AI\Platform\Result\ToolCall;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Runs the calls of a round one after the other, as ever — except several `delegate_task` of the
 * same round, which run side by side: each in a fiber of its own, resumed in turn while the others
 * wait for their model or for the device.
 *
 * Deliberately not the vendor's fiber executor for everything: a sub-task's own calls stay
 * sequential inside its fiber, and this executor says which delegation it resumes
 * (App\Ai\Subagent\DelegationSlot), which is what the per-sub-task state hangs on (the scope, the
 * usage collector, the step a call goes under, the connection to the device). One delegation, or
 * none, takes the old path untouched.
 *
 * A fiber only gives the hand back where the code waits and says so (`Fiber::suspend()`):
 * App\Http\FiberAwareHttpClient for a completion, App\Mcp\Transport\ReverseTransport for a device.
 */
final readonly class DelegationInterleavingExecutor implements ToolExecutorInterface
{
    public const string DELEGATE = 'delegate_task';
    private const int IDLE_MICROSECONDS = 2_000;

    public function __construct(
        #[Autowire(service: 'ai.toolbox.'.AgentFactory::AGENT)]
        private ToolboxInterface $toolbox,
        private DelegationSlot $slot,
    ) {
    }

    /**
     * @param ToolCall[] $toolCalls
     *
     * @return \Generator<int, UpdateInterface, mixed, ToolResult[]>
     */
    public function execute(array $toolCalls): \Generator
    {
        $delegations = array_filter($toolCalls, static fn (ToolCall $call): bool => self::DELEGATE === $call->getName());
        // not from Fiber::getCurrent(): a worker may itself run its handler in a fiber
        $sideBySide = \count($delegations) > 1 && null === $this->slot->current();

        $results = [];
        $fibers = [];
        foreach ($toolCalls as $index => $toolCall) {
            yield new Progress(Progress::STAGE_TOOL_CALL, \sprintf('Executing tool "%s".', $toolCall->getName()), $toolCall);

            if ($sideBySide && isset($delegations[$index])) {
                $fiber = new \Fiber(fn (): ToolResult => $this->toolbox->execute($toolCall));
                $this->slot->during($index, $fiber->start(...));
                $fibers[$index] = $fiber;

                continue;
            }

            $results[$index] = $this->toolbox->execute($toolCall);
        }

        while ([] !== $fibers) {
            $ended = false;
            foreach ($fibers as $index => $fiber) {
                if (!$fiber->isTerminated()) {
                    $this->slot->during($index, $fiber->resume(...));
                }

                if ($fiber->isTerminated()) {
                    $results[$index] = $fiber->getReturn();
                    unset($fibers[$index]);
                    $ended = true;
                }
            }

            // every one of them waits on something outside: do not spin while it comes
            if (!$ended) {
                usleep(self::IDLE_MICROSECONDS);
            }
        }

        ksort($results);

        return array_values($results);
    }
}

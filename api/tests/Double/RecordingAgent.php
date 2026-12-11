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

namespace App\Tests\Double;

use App\Ai\Subagent\SubagentScope;
use Symfony\AI\Agent\AgentInterface;
use Symfony\AI\Agent\Execution\Execution;
use Symfony\AI\Agent\Execution\Update\Result;
use Symfony\AI\Platform\Message\MessageBag;
use Symfony\AI\Platform\Message\UserMessage;
use Symfony\AI\Platform\Result\ResultInterface;

/**
 * An agent that records what it was called with and returns (or throws) a scripted outcome.
 * Used by the subagent tests, where the point is the options and the scope state at call time.
 *
 * Execution is lazy (ai-agent 0.13): nothing below runs at call() time, only once the returned
 * Execution is consumed (getResult()/getContent()/iteration) — exactly like the real Agent, and
 * the reason SubagentRunner::run() must call ->getResult() inside its try block. Recording
 * $scopeWasActive from inside the factory, not from call() itself, is what makes
 * testTheScopeIsOpenDuringTheCallAndClosedAfterwards actually exercise that ordering.
 */
final class RecordingAgent implements AgentInterface
{
    /** @var array<string, mixed> */
    public array $options = [];

    public string|MessageBag|UserMessage|null $input = null;

    public bool $scopeWasActive = false;

    public int $calls = 0;

    /**
     * Hook to reproduce what happens *during* the platform invocation the real agent would make —
     * SubagentUsageListener firing on each completion, in particular.
     */
    public ?\Closure $onCall = null;

    private ?SubagentScope $scope = null;

    public function __construct(private readonly ResultInterface|\Throwable $outcome)
    {
    }

    public function observe(SubagentScope $scope): static
    {
        $this->scope = $scope;

        return $this;
    }

    public function call(string|MessageBag|UserMessage $input, array $options = []): Execution
    {
        return new Execution(function () use ($input, $options): \Generator {
            ++$this->calls;
            $this->input = $input;
            $this->options = $options;
            $this->scopeWasActive = true === $this->scope?->isActive();

            if (null !== $this->onCall) {
                ($this->onCall)();
            }

            if ($this->outcome instanceof \Throwable) {
                throw $this->outcome;
            }

            yield new Result($this->outcome);
        });
    }

    public function getName(): string
    {
        return 'recording';
    }
}

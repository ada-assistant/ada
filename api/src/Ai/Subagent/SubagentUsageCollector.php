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

namespace App\Ai\Subagent;

use Symfony\Contracts\Service\ResetInterface;

/**
 * Accumulates the token usage of every completion a delegated sub-task makes, fed per invocation
 * by App\EventListener\SubagentUsageListener.
 *
 * ai-agent 0.13's Execution\Runner now merges every intermediate round's metadata into the final
 * result itself (App\Ai\Subagent\SubagentRunner::usageOf() reads that as a fallback), which closes
 * what used to be an outright gap under 0.12 — but this collector stays the primary source: it
 * accumulates independently of that vendor behavior, per round, the moment each completion
 * converts, rather than trusting a single merged total read back at the very end. Kept per
 * delegation (DelegationSlot): the completions of sub-tasks running side by side interleave.
 */
class SubagentUsageCollector implements ResetInterface
{
    /** @var array<int|string, array{0: int, 1: int, 2: int}> prompt, completion and cached tokens, by delegation slot */
    private array $usage = [];

    public function __construct(private readonly ?DelegationSlot $slot = null)
    {
    }

    public function add(int $promptTokens, int $completionTokens, int $cachedTokens = 0): void
    {
        $usage = $this->usage[$this->key()] ?? [0, 0, 0];
        $this->usage[$this->key()] = [$usage[0] + $promptTokens, $usage[1] + $completionTokens, $usage[2] + $cachedTokens];
    }

    /**
     * @return array{0: int, 1: int, 2: int} [promptTokens, completionTokens, cachedTokens] of the running sub-task, and starts it over
     */
    public function drain(): array
    {
        $drained = $this->usage[$this->key()] ?? [0, 0, 0];
        unset($this->usage[$this->key()]);

        return $drained;
    }

    /**
     * Starts the running sub-task's count over; between two messages, everything.
     */
    public function reset(): void
    {
        if (null === $this->slot?->current()) {
            $this->usage = [];

            return;
        }

        unset($this->usage[$this->key()]);
    }

    private function key(): int|string
    {
        return $this->slot?->current() ?? '';
    }
}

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
 * converts, rather than trusting a single merged total read back at the very end.
 */
class SubagentUsageCollector implements ResetInterface
{
    private int $promptTokens = 0;
    private int $completionTokens = 0;
    private int $cachedTokens = 0;

    public function add(int $promptTokens, int $completionTokens, int $cachedTokens = 0): void
    {
        $this->cachedTokens += $cachedTokens;
        $this->promptTokens += $promptTokens;
        $this->completionTokens += $completionTokens;
    }

    /**
     * @return array{0: int, 1: int, 2: int} [promptTokens, completionTokens, cachedTokens], and starts over
     */
    public function drain(): array
    {
        $drained = [$this->promptTokens, $this->completionTokens, $this->cachedTokens];
        $this->reset();

        return $drained;
    }

    public function reset(): void
    {
        $this->promptTokens = 0;
        $this->completionTokens = 0;
        $this->cachedTokens = 0;
    }
}

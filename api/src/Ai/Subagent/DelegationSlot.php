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
 * Which of the delegations running side by side has the hand right now. Only one piece of code runs
 * at a time: App\Ai\Toolbox\DelegationInterleavingExecutor names the delegation it resumes, and
 * whatever keeps a state per sub-task (its scope, its token usage, the step its calls go under, its
 * connection to the device) files it under that name.
 *
 * Not read from `Fiber::getCurrent()`: code of a sub-task also runs in fibers of its own (the MCP
 * client does), where the running fiber is no longer the delegation's. Null when delegations do not
 * overlap — a single one, the usual case — and everything then behaves as it always did.
 */
class DelegationSlot implements ResetInterface
{
    private ?int $current = null;

    public function current(): ?int
    {
        return $this->current;
    }

    /**
     * @template T
     *
     * @param \Closure(): T $step runs the delegation `$slot` until it ends or waits
     *
     * @return T
     */
    public function during(int $slot, \Closure $step): mixed
    {
        $previous = $this->current;
        $this->current = $slot;
        try {
            return $step();
        } finally {
            $this->current = $previous;
        }
    }

    public function reset(): void
    {
        $this->current = null;
    }
}

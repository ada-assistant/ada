<?php

declare(strict_types=1);

namespace Ada\Cli\Tests\Support;

use Ada\Cli\Support\Clock;

/** moves on by a fixed step each time it is read, so a time budget runs out after a known number of checks */
final class SteppingClock implements Clock
{
    public function __construct(private readonly float $step, private float $now = 1_000_000.0)
    {
    }

    public function now(): float
    {
        $now = $this->now;
        $this->now += $this->step;

        return $now;
    }
}

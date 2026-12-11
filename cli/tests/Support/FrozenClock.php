<?php

declare(strict_types=1);

namespace Ada\Cli\Tests\Support;

use Ada\Cli\Support\Clock;

final class FrozenClock implements Clock
{
    public function __construct(private float $now = 1_000_000.0)
    {
    }

    public function now(): float
    {
        return $this->now;
    }

    public function advance(float $seconds): void
    {
        $this->now += $seconds;
    }
}

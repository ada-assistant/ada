<?php

declare(strict_types=1);

namespace Ada\Cli\Support;

interface Clock
{
    public function now(): float;
}

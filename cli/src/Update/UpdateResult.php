<?php

declare(strict_types=1);

namespace Ada\Cli\Update;

final readonly class UpdateResult
{
    public function __construct(public bool $ok, public string $message)
    {
    }
}

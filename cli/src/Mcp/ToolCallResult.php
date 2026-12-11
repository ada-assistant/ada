<?php

declare(strict_types=1);

namespace Ada\Cli\Mcp;

final readonly class ToolCallResult
{
    public function __construct(
        public string $text,
        public bool $isError,
    ) {
    }
}

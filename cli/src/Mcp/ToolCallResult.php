<?php

declare(strict_types=1);

namespace Ada\Cli\Mcp;

final readonly class ToolCallResult
{
    public function __construct(
        public string $text,
        public bool $isError,
        // more for the model than the tool's own output: sent as a block of its own, the output stays what the tool wrote
        public ?string $note = null,
    ) {
    }
}

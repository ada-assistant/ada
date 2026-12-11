<?php

declare(strict_types=1);

namespace Ada\Cli\Tool;

/**
 * An application-level tool failure — a missing argument, a file that isn't a directory, a
 * command that timed out. Caught by Ada\Cli\Mcp\LocalToolServer and turned into a `CallToolResult`
 * with `isError: true`, exactly like Ada\Cli\Policy\PathRefusedException — the model reads it and
 * decides what to do next, the turn never aborts.
 */
final class ToolCallException extends \RuntimeException
{
    public static function because(string $message): self
    {
        return new self($message);
    }
}

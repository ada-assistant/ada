<?php

declare(strict_types=1);

namespace Ada\Cli\Mcp;

use Ada\Cli\Policy\AuditDecision;

/**
 * One step of a local tool call, as the UI needs it: never file content, only the tool, what it was
 * pointed at (a path or a command), how it ended and a one-line summary. A write that went through
 * also names the paths it touched and, for an edit, how many lines it added and removed.
 */
final readonly class ToolCallReport
{
    /**
     * @param ?array{added: int, removed: int} $changes
     * @param list<string>                     $files
     * @param list<string>                     $output    the last lines a running tool printed (Progress only)
     * @param bool                             $inSubtask the server asked for it from a delegated sub-task, not from the main turn
     */
    public function __construct(
        public string $toolName,
        public ?string $target,
        public ToolCallPhase $phase,
        public ?AuditDecision $decision = null,
        public bool $isError = false,
        public string $summary = '',
        public float $durationMs = 0.0,
        public ?array $changes = null,
        public array $files = [],
        public array $output = [],
        public bool $inSubtask = false,
    ) {
    }

    /**
     * @param array<string, mixed> $arguments
     */
    public static function finished(string $toolName, array $arguments, ToolCallResult $result, AuditDecision $decision, float $durationMs, bool $inSubtask = false): self
    {
        $wrote = AuditDecision::Executed === $decision && !$result->isError;

        return new self(
            $toolName,
            ToolCallSummary::describe($arguments),
            ToolCallPhase::Finished,
            $decision,
            $result->isError,
            ToolCallSummary::summarize($toolName, $result, $decision),
            $durationMs,
            $wrote ? ToolCallSummary::changes($toolName, $result->text) : null,
            $wrote ? ToolCallSummary::files($toolName, $arguments) : [],
            inSubtask: $inSubtask,
        );
    }
}

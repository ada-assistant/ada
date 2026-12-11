<?php

declare(strict_types=1);

namespace Ada\Cli\Tool\Shell;

use Symfony\Component\Process\Process;

/**
 * One command left running: its process, and what it printed, kept in a ring of BUFFER_BYTES (stdout
 * and stderr interleaved as they were read). The model reads from a cursor, so each `shell_output`
 * gives what is new; what the ring dropped before it was read is counted, never silently lost.
 */
final class BackgroundTask
{
    public const int BUFFER_BYTES = 1_048_576;

    private string $buffer = '';
    private int $dropped = 0;
    private int $modelCursor = 0;
    private TaskStatus $status = TaskStatus::Running;
    private ?int $exitCode = null;
    private ?float $endedAt = null;

    public function __construct(
        public readonly string $id,
        public readonly string $conversation,
        public readonly string $command,
        public readonly string $cwd,
        public readonly Process $process,
        public readonly ?int $pgid,
        public readonly string $tmp,
        public readonly float $startedAt,
    ) {
    }

    public function append(string $chunk): void
    {
        if ('' === $chunk) {
            return;
        }

        $this->buffer .= $chunk;
        $excess = \strlen($this->buffer) - self::BUFFER_BYTES;
        if ($excess > 0) {
            $kept = mb_strcut($this->buffer, $excess);
            $this->dropped += \strlen($this->buffer) - \strlen($kept);
            $this->buffer = $kept;
        }
    }

    /**
     * @return array{output: string, omitted: int} what was printed since the last call; `omitted` is how much of it the ring had already dropped
     */
    public function readNew(): array
    {
        $total = $this->dropped + \strlen($this->buffer);
        $from = max($this->modelCursor, $this->dropped);
        $omitted = $from - $this->modelCursor;
        $output = substr($this->buffer, $from - $this->dropped);
        $this->modelCursor = $total;

        return ['output' => $output, 'omitted' => $omitted];
    }

    // for the person, never moves the model's cursor
    public function tail(int $chars): string
    {
        $length = \strlen($this->buffer);

        return $length <= $chars ? $this->buffer : mb_strcut($this->buffer, $length - $chars);
    }

    public function status(): TaskStatus
    {
        return $this->status;
    }

    public function isRunning(): bool
    {
        return TaskStatus::Running === $this->status;
    }

    public function exitCode(): ?int
    {
        return $this->exitCode;
    }

    public function end(TaskStatus $status, ?int $exitCode, float $at): void
    {
        $this->status = $status;
        $this->exitCode = $exitCode;
        $this->endedAt = $at;
    }

    public function seconds(float $now): float
    {
        return max(0.0, ($this->endedAt ?? $now) - $this->startedAt);
    }
}

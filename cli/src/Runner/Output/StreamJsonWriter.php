<?php

declare(strict_types=1);

namespace Ada\Cli\Runner\Output;

use Ada\Cli\Mcp\ToolCallPhase;
use Ada\Cli\Mcp\ToolCallReport;
use Ada\Cli\Support\Clock;

/**
 * `-p --output stream-json`: one JSON object per line on stdout while the turn runs, for a script or
 * a tool that wraps `ada`. Fields are only ever added. A line names a tool, its target and its
 * summary — never what was read or written, nor the output of a command.
 */
final class StreamJsonWriter
{
    private const array STEP_FIELDS = ['tool', 'label', 'detail', 'started_at', 'ended_at', 'ok'];

    /** @var array<string, string> the text already emitted, by stream */
    private array $emitted = [];

    /**
     * @param \Closure(string): void $write one line, without its newline
     */
    public function __construct(private readonly \Closure $write, private readonly Clock $clock)
    {
    }

    /**
     * @param array<string, mixed> $fields
     */
    public function line(string $type, array $fields = []): void
    {
        ($this->write)(json_encode(
            ['type' => $type, 'ts' => round($this->clock->now(), 3)] + $fields,
            \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE | \JSON_INVALID_UTF8_SUBSTITUTE,
        ));
    }

    /**
     * The server sends the whole text of an answer each time: only what is new goes out, so a frame
     * replayed after a reconnection says nothing, and a text that no longer starts with what was
     * emitted is sent whole, flagged `replace`.
     *
     * @param array<string, mixed> $event an `assistant_start`, `assistant_update` or `assistant_final`
     */
    public function text(array $event): void
    {
        $stream = (string) ($event['stream_id'] ?? '');
        $content = (string) ($event['content'] ?? '');
        $before = $this->emitted[$stream] ?? '';
        if ($content === $before) {
            return;
        }

        $this->emitted[$stream] = $content;
        if ('' !== $before && !str_starts_with($content, $before)) {
            $this->line('text', ['stream_id' => $stream, 'text' => $content, 'replace' => true]);

            return;
        }

        $this->line('text', ['stream_id' => $stream, 'text' => substr($content, \strlen($before))]);
    }

    public function tool(ToolCallReport $report): void
    {
        // what a command prints is content: never in the stream
        if (ToolCallPhase::Progress === $report->phase) {
            return;
        }

        $fields = ['phase' => ToolCallPhase::Finished === $report->phase ? 'ended' : 'started', 'tool' => $report->toolName, 'target' => $report->target];
        if ($report->inSubtask) {
            $fields['in_subtask'] = true;
        }
        if (ToolCallPhase::Finished === $report->phase) {
            $fields += ['ok' => !$report->isError, 'summary' => $report->summary, 'duration_ms' => (int) round($report->durationMs)];
        }

        $this->line('tool', $fields);
    }

    /**
     * The steps the server ran itself (a web search, a fetch), as it reports them.
     *
     * @param array<string, mixed> $event an `assistant_steps`
     */
    public function steps(array $event): void
    {
        $steps = [];
        foreach (\is_array($event['steps'] ?? null) ? $event['steps'] : [] as $step) {
            if (\is_array($step)) {
                $steps[] = array_intersect_key($step, array_flip(self::STEP_FIELDS));
            }
        }

        $this->line('step', ['stream_id' => (string) ($event['stream_id'] ?? ''), 'steps' => $steps]);
    }
}

<?php

declare(strict_types=1);

namespace Ada\Cli\Tui\Transcript;

use Ada\Cli\Mcp\ToolCallPhase;
use Ada\Cli\Mcp\ToolCallReport;
use Ada\Cli\Tui\TerminalText;
use Symfony\Component\Tui\Widget\TextWidget;

/**
 * What a delegated sub-task did on this machine, in one widget: a running line naming the call in
 * flight, then "N calls · 3.1 s". Ctrl+O lists the calls under it. The calls it reports are the
 * server's own (a sub-task reads on its own), not the user's, hence one line rather than one per call.
 */
final class SubtaskBlock
{
    /** @var list<array{call: string, summary: string, failed: bool}> */
    private array $calls = [];
    private ?string $running = null;
    private float $durationMs = 0.0;
    private bool $open = true;
    private bool $expanded = false;

    public function __construct(private readonly TextWidget $widget)
    {
        $this->refresh();
    }

    public function widget(): TextWidget
    {
        return $this->widget;
    }

    public function isOpen(): bool
    {
        return $this->open;
    }

    public function isExpanded(): bool
    {
        return $this->expanded;
    }

    public function count(): int
    {
        return \count($this->calls);
    }

    public function record(ToolCallReport $report): void
    {
        $call = $report->toolName.(null === $report->target || '' === $report->target ? '' : '('.$report->target.')');

        if (ToolCallPhase::Started === $report->phase) {
            $this->running = $call;
        } elseif (ToolCallPhase::Finished === $report->phase) {
            $this->running = null;
            $this->calls[] = ['call' => $call, 'summary' => $report->summary, 'failed' => $report->isError];
            $this->durationMs += $report->durationMs;
        } else {
            return;
        }

        $this->refresh();
    }

    public function close(): void
    {
        $this->open = false;
        $this->running = null;
        $this->refresh();
    }

    public function toggle(): void
    {
        $this->expanded = !$this->expanded;
        $this->refresh();
    }

    private function refresh(): void
    {
        $failed = \count(array_filter($this->calls, static fn (array $c): bool => $c['failed']));
        $count = \count($this->calls);
        $tally = \sprintf('%d %s', $count, 1 === $count ? 'call' : 'calls').($failed > 0 ? \sprintf(', %d failed', $failed) : '').' · '.ToolActivityLine::duration($this->durationMs);

        $text = $this->open
            ? ToolActivityLine::format(ToolState::Running, 'sub-task', null === $this->running ? $tally : $this->running, null, null)
            : ToolActivityLine::format($failed > 0 ? ToolState::Error : ToolState::Done, 'sub-task', null, $tally, null);

        if ($this->expanded) {
            foreach ($this->calls as $c) {
                $text .= "\n    ".($c['failed'] ? '✗ ' : '· ').TerminalText::sanitize($c['call']).('' === $c['summary'] ? '' : ' — '.TerminalText::sanitize($c['summary']));
            }
        }

        $this->widget->setText($text);
    }
}

<?php

declare(strict_types=1);

namespace Ada\Cli\Tui\Transcript;

use Symfony\Component\Tui\Widget\TextWidget;

/**
 * One tool call in the transcript: a single widget, redrawn in place as the call goes from running
 * to done or failed.
 */
final class ToolBlock
{
    private ToolState $state = ToolState::Running;
    private ?string $summary = null;
    private ?float $durationMs = null;

    /** @var list<string> */
    private array $output = [];

    public function __construct(
        public readonly string $key,
        private readonly string $label,
        private readonly ?string $detail,
        private readonly TextWidget $widget,
    ) {
        $this->refresh();
    }

    public function widget(): TextWidget
    {
        return $this->widget;
    }

    public function isRunning(): bool
    {
        return ToolState::Running === $this->state;
    }

    /**
     * @param list<string> $lines
     */
    public function setOutput(array $lines): void
    {
        if ($this->isRunning() && $lines !== $this->output) {
            $this->output = $lines;
            $this->refresh();
        }
    }

    public function finish(?string $summary, bool $isError, ?float $durationMs): void
    {
        $this->state = $isError ? ToolState::Error : ToolState::Done;
        $this->summary = $summary;
        $this->durationMs = $durationMs;
        $this->output = [];
        $this->refresh();
    }

    private function refresh(): void
    {
        $this->widget->setText(ToolActivityLine::format($this->state, $this->label, $this->detail, $this->summary, $this->durationMs, $this->output));
    }
}

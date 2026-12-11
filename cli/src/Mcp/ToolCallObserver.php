<?php

declare(strict_types=1);

namespace Ada\Cli\Mcp;

/**
 * The hook between ToolCallHandler and whoever wants to show what a tool call is doing — the TUI.
 * Nothing registered, nothing happens.
 */
final class ToolCallObserver
{
    private ?\Closure $listener = null;

    /**
     * @param (callable(ToolCallReport): void)|null $listener
     */
    public function setListener(?callable $listener): void
    {
        $this->listener = null === $listener ? null : $listener(...);
    }

    public function notify(ToolCallReport $report): void
    {
        if (null !== $this->listener) {
            ($this->listener)($report);
        }
    }
}

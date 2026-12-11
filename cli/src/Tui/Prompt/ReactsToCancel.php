<?php

declare(strict_types=1);

namespace Ada\Cli\Tui\Prompt;

/**
 * A prompt that has something to do when Escape dismisses it — a question is not forgotten
 * silently, the user is told it was left unanswered.
 */
interface ReactsToCancel
{
    public function onCancel(): void;
}

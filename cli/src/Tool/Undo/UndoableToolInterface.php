<?php

declare(strict_types=1);

namespace Ada\Cli\Tool\Undo;

/**
 * A write tool that can say, before it runs, what it is about to change. Every tool that changes
 * the workspace implements it, or `/undo` silently skips it.
 */
interface UndoableToolInterface
{
    /**
     * Called after the policy accepted the call and before it runs; nothing is recorded unless the
     * call then succeeds. May throw: the call itself fails the same way, and nothing is recorded.
     *
     * @param array<string, mixed> $arguments
     *
     * @return list<UndoEntry>
     */
    public function snapshot(array $arguments): array;
}

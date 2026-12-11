<?php

declare(strict_types=1);

namespace Ada\Cli\Tui;

/**
 * The text of the task panel under the transcript. Pure, so the layout only has to show it.
 *
 * @phpstan-type Task array{content: string, status: 'pending'|'in_progress'|'done'}
 */
final class TodoPanelText
{
    private const array MARKS = ['pending' => '☐', 'in_progress' => '◐', 'done' => '☑'];

    /**
     * @param list<Task> $tasks
     */
    public static function render(array $tasks): string
    {
        if ([] === $tasks) {
            return '';
        }

        $done = \count(array_filter($tasks, static fn (array $t): bool => 'done' === $t['status']));
        $lines = [\sprintf('Tasks %d/%d', $done, \count($tasks))];
        foreach ($tasks as $task) {
            // model text: nothing in it may reach the terminal as a control sequence
            $lines[] = \sprintf('  %s %s', self::MARKS[$task['status']], TerminalText::sanitize($task['content']));
        }

        return implode("\n", $lines);
    }
}

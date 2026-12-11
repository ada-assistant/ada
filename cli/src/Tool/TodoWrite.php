<?php

declare(strict_types=1);

namespace Ada\Cli\Tool;

use Ada\Cli\Mcp\ConversationHandle;
use Ada\Cli\Mcp\TodoList;
use Ada\Cli\Tui\TerminalText;

/**
 * `todo_write` — read-only in the policy sense: it only fills a list shown under the transcript and
 * never touches the disk. It replaces the whole list each time.
 *
 * @phpstan-import-type Task from TodoList
 */
final class TodoWrite implements LocalToolInterface
{
    private const int MAX_TASKS = 50;
    private const int MAX_LENGTH = 300;
    private const array STATUSES = ['pending', 'in_progress', 'done'];

    public function __construct(
        private readonly TodoList $list,
        private readonly ConversationHandle $conversation,
    ) {
    }

    public function name(): string
    {
        return 'todo_write';
    }

    public function title(): string
    {
        return 'Update the task list';
    }

    public function description(): string
    {
        return 'Replaces the visible task list for work in several steps. Send the whole list every time, '
            .'keep one task in_progress, and mark each task done as soon as it is. An empty list clears it.';
    }

    public function readOnly(): bool
    {
        return true;
    }

    public function inputSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'todos' => [
                    'type' => 'array',
                    'maxItems' => self::MAX_TASKS,
                    'description' => 'The whole list, in order.',
                    'items' => [
                        'type' => 'object',
                        'properties' => [
                            'content' => ['type' => 'string', 'description' => 'What to do, in one short line.'],
                            'status' => ['type' => 'string', 'enum' => self::STATUSES],
                        ],
                        'required' => ['content', 'status'],
                    ],
                ],
            ],
            'required' => ['todos'],
        ];
    }

    public function call(array $arguments): string
    {
        $raw = $arguments['todos'] ?? null;
        if (!\is_array($raw) || \count($raw) > self::MAX_TASKS) {
            throw ToolCallException::because(\sprintf('"todos" must be a list of at most %d tasks.', self::MAX_TASKS));
        }

        /** @var list<Task> $tasks */
        $tasks = [];
        foreach (array_values($raw) as $i => $item) {
            $content = \is_array($item) && \is_string($item['content'] ?? null) ? trim(TerminalText::sanitize($item['content'])) : '';
            if ('' === $content) {
                throw ToolCallException::because(\sprintf('Task %d has no "content".', $i + 1));
            }
            $status = $item['status'] ?? null;
            if (!\in_array($status, self::STATUSES, true)) {
                throw ToolCallException::because(\sprintf('Task %d: "status" must be one of %s.', $i + 1, implode(', ', self::STATUSES)));
            }
            $tasks[] = ['content' => mb_substr($content, 0, self::MAX_LENGTH), 'status' => $status];
        }

        $this->list->replace($this->conversation->require(), $tasks);

        return ToolOutput::encode([
            'status' => 'updated',
            'tasks' => \count($tasks),
            'in_progress' => \count(array_filter($tasks, static fn (array $t): bool => 'in_progress' === $t['status'])),
        ]);
    }
}

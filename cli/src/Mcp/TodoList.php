<?php

declare(strict_types=1);

namespace Ada\Cli\Mcp;

/**
 * The task list the model keeps through `todo_write`, one per conversation: the tool replaces it
 * whole, and it lives only as long as this process. `$fresh` is consumed once by the session, which
 * turns it into a `cli.todo` event.
 *
 * @phpstan-type Task array{content: string, status: 'pending'|'in_progress'|'done'}
 */
final class TodoList
{
    /** @var array<string, list<Task>> */
    private array $lists = [];
    private ?string $fresh = null;

    /**
     * @param list<Task> $tasks
     */
    public function replace(string $conversation, array $tasks): void
    {
        if ([] === $tasks) {
            unset($this->lists[$conversation]);
        } else {
            $this->lists[$conversation] = $tasks;
        }
        $this->fresh = $conversation;
    }

    /**
     * @return list<Task>
     */
    public function tasks(?string $conversation): array
    {
        return null === $conversation ? [] : ($this->lists[$conversation] ?? []);
    }

    /**
     * @return array{conversation: string, tasks: list<Task>}|null the list written since the last call, once
     */
    public function takeFresh(): ?array
    {
        if (null === $this->fresh) {
            return null;
        }
        $conversation = $this->fresh;
        $this->fresh = null;

        return ['conversation' => $conversation, 'tasks' => $this->tasks($conversation)];
    }
}

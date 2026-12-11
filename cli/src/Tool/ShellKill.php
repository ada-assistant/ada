<?php

declare(strict_types=1);

namespace Ada\Cli\Tool;

use Ada\Cli\Tool\Shell\BackgroundTasks;

/**
 * `shell_kill` — stops a background command and every process it started. Never read-only: the
 * user is asked each time.
 */
final readonly class ShellKill implements LocalToolInterface
{
    public function __construct(private BackgroundTasks $tasks)
    {
    }

    public function name(): string
    {
        return 'shell_kill';
    }

    public function title(): string
    {
        return 'Stop a background command';
    }

    public function description(): string
    {
        return 'Stops a background command (shell_run with background: true) and what it started, and returns what it had not printed yet. Always asks for approval.';
    }

    public function readOnly(): bool
    {
        return false;
    }

    public function inputSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'task_id' => ['type' => 'string', 'description' => 'The task_id shell_run returned.'],
            ],
            'required' => ['task_id'],
        ];
    }

    public function call(array $arguments): string
    {
        $id = isset($arguments['task_id']) ? (string) $arguments['task_id'] : throw ToolCallException::because('"task_id" is required.');
        $data = $this->tasks->kill($id);
        $data['output'] = ShellRun::truncate((string) $data['output']);

        return ToolOutput::encode($data);
    }
}

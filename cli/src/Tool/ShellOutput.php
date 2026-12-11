<?php

declare(strict_types=1);

namespace Ada\Cli\Tool;

use Ada\Cli\Tool\Shell\BackgroundTasks;

/**
 * `shell_output` — read-only: what a background command printed since the last call, and whether it
 * still runs. Only the tasks of the current conversation answer.
 */
final readonly class ShellOutput implements LocalToolInterface
{
    public function __construct(private BackgroundTasks $tasks)
    {
    }

    public function name(): string
    {
        return 'shell_output';
    }

    public function title(): string
    {
        return 'Read a background command';
    }

    public function description(): string
    {
        return 'Reads what a background command (shell_run with background: true) printed since the last call, and says whether it still runs, its exit code included. Never waits: call it again later for more.';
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
                'task_id' => ['type' => 'string', 'description' => 'The task_id shell_run returned.'],
            ],
            'required' => ['task_id'],
        ];
    }

    public function call(array $arguments): string
    {
        $id = isset($arguments['task_id']) ? (string) $arguments['task_id'] : throw ToolCallException::because('"task_id" is required.');
        $data = $this->tasks->readNew($id);
        $data['output'] = ShellRun::truncate((string) $data['output']);

        return ToolOutput::encode($data);
    }
}

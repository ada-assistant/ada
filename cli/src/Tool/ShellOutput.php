<?php

declare(strict_types=1);

namespace Ada\Cli\Tool;

use Ada\Cli\Tool\Shell\BackgroundTasks;
use Ada\Cli\Tool\Shell\KeptOutputs;

/**
 * `shell_output` — read-only: what a background command printed since the last call, and whether it
 * still runs. Only the tasks of the current conversation answer.
 */
final readonly class ShellOutput implements LocalToolInterface
{
    public function __construct(private BackgroundTasks $tasks, private ?KeptOutputs $kept = null)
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
        return 'With task_id: reads what a background command (shell_run with background: true) printed since the last call, and says whether it still runs, its exit code included. Never waits: call it again later for more. '
            .'With output_id: reads the full output of a command whose result was cut, by lines (offset, limit) or only the lines holding a text (search).';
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
                'output_id' => ['type' => 'string', 'description' => 'The output_id of a result that was cut. Instead of task_id.'],
                'stream' => ['type' => 'string', 'enum' => ['stdout', 'stderr'], 'description' => 'With output_id: which output to read.', 'default' => 'stdout'],
                'search' => ['type' => 'string', 'description' => 'With output_id: only the lines holding this text (case ignored), with their numbers.'],
                'offset' => ['type' => 'integer', 'description' => 'With output_id: first line to return, or first match with search.', 'default' => 1, 'minimum' => 1],
                'limit' => ['type' => 'integer', 'description' => 'With output_id: how many lines ('.KeptOutputs::MAX_LINES.' at most).', 'default' => 200, 'minimum' => 1],
            ],
        ];
    }

    public function call(array $arguments): string
    {
        if (isset($arguments['output_id']) && '' !== (string) $arguments['output_id']) {
            if (isset($arguments['task_id'])) {
                throw ToolCallException::because('Give "task_id" or "output_id", not both.');
            }

            $kept = $this->kept ?? throw ToolCallException::because('No command output is kept in this session.');
            $search = isset($arguments['search']) && '' !== (string) $arguments['search'] ? (string) $arguments['search'] : null;

            return ToolOutput::encode($kept->read(
                (string) $arguments['output_id'],
                'stderr' === ($arguments['stream'] ?? 'stdout') ? 'stderr' : 'stdout',
                (int) ($arguments['offset'] ?? 1),
                isset($arguments['limit']) ? (int) $arguments['limit'] : null,
                $search,
            ));
        }

        $id = isset($arguments['task_id']) ? (string) $arguments['task_id'] : throw ToolCallException::because('"task_id" or "output_id" is required.');
        $data = $this->tasks->readNew($id);
        $data['output'] = ShellRun::truncate((string) $data['output']);

        return ToolOutput::encode($data);
    }
}

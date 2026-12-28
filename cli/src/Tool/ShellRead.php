<?php

declare(strict_types=1);

namespace Ada\Cli\Tool;

use Ada\Cli\Policy\CommandClass;
use Ada\Cli\Policy\CommandClassifier;

/**
 * `shell_read` — the read-only twin of `shell_run`: it runs a command only if
 * Ada\Cli\Policy\CommandClassifier proves it merely reads, and then needs no approval. Anything
 * else is refused here, never run: the model is told to use `shell_run`, which asks the human.
 * Same sandbox, network off, as every shell command.
 */
final readonly class ShellRead implements StreamingToolInterface
{
    public function __construct(private ShellRun $shell, private CommandClassifier $classifier)
    {
    }

    public function name(): string
    {
        return 'shell_read';
    }

    public function title(): string
    {
        return 'Run a read-only shell command';
    }

    public function description(): string
    {
        return 'Runs a read-only shell command (ls, cat, grep, rg, find, git status/diff/log/show…) in the workspace, without asking. Refuses anything that could write or run code: use shell_run for those.';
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
                'command' => ['type' => 'string', 'description' => 'The read-only command line to run.'],
                'cwd' => ['type' => 'string', 'description' => 'Working directory, relative to the workspace root.', 'default' => '.'],
                'timeout' => ['type' => 'integer', 'description' => 'Timeout in seconds.', 'default' => 30, 'minimum' => 1],
            ],
            'required' => ['command'],
        ];
    }

    public function call(array $arguments): string
    {
        return $this->callStreaming($arguments, static function (array $lines): void {
        });
    }

    public function callStreaming(array $arguments, \Closure $onOutput): string
    {
        $command = isset($arguments['command']) ? (string) $arguments['command'] : throw ToolCallException::because('"command" is required.');

        $class = $this->classifier->classify($command);
        if (CommandClass::Forbidden === $class) {
            throw ToolCallException::because('This command is refused by the local policy (sudo, a pipe into a shell, a destructive form): no tool will run it. Do it another way, or tell the user what to run themselves.');
        }
        if (CommandClass::ReadOnly !== $class) {
            throw ToolCallException::because('This command is not provably read-only, so shell_read does not run it. Use shell_run: it asks the user first.');
        }

        return $this->shell->callStreaming([
            'command' => $command,
            'cwd' => $arguments['cwd'] ?? '.',
            'timeout' => $arguments['timeout'] ?? 30,
            'network' => false,
        ], $onOutput);
    }
}

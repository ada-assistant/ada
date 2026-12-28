<?php

declare(strict_types=1);

namespace Ada\Cli\Mcp;

use Ada\Cli\Policy\AuditDecision;

/**
 * The two short strings the UI shows for a tool call: what it was pointed at, and how it ended.
 */
final class ToolCallSummary
{
    private const int MAX_ERROR_LENGTH = 80;

    /**
     * What the call acts on — the command line for `shell_run`, the path for a filesystem tool —
     * never `content` (fs_write's proposed bytes) or anything else that could carry file content.
     * Every current tool's "what" argument is named one of these two; a future tool with a different
     * shape simply shows no target, which is safe by construction rather than a shape this has to be
     * told about.
     *
     * @param array<string, mixed> $arguments
     */
    public static function describe(array $arguments): ?string
    {
        if (isset($arguments['paths']) && \is_array($arguments['paths'])) {
            return \sprintf('%d paths', \count($arguments['paths']));
        }

        // one edit across several files
        if (isset($arguments['files']) && \is_array($arguments['files'])) {
            $names = array_values(array_filter(array_map(static fn (mixed $file): mixed => \is_array($file) ? ($file['path'] ?? null) : null, $arguments['files']), '\is_string'));

            return \sprintf('%d files: %s%s', \count($arguments['files']), implode(', ', \array_slice($names, 0, 2)), \count($names) > 2 ? \sprintf(', +%d', \count($names) - 2) : '');
        }

        if (isset($arguments['moves']) && \is_array($arguments['moves'])) {
            $folders = [];
            foreach ($arguments['moves'] as $move) {
                $folder = \is_array($move) ? ($move['into'] ?? (isset($move['to']) && \is_string($move['to']) ? \dirname($move['to']) : null)) : null;
                if (\is_string($folder)) {
                    $folders[$folder] = true;
                }
            }

            $names = array_keys($folders);
            $shown = implode(', ', \array_slice($names, 0, 2));

            return \sprintf('%d moves → %s%s', \count($arguments['moves']), $shown, \count($names) > 2 ? \sprintf(', +%d', \count($names) - 2) : '');
        }

        if (isset($arguments['from'], $arguments['to']) && \is_string($arguments['from']) && \is_string($arguments['to'])) {
            return $arguments['from'].' → '.$arguments['to'];
        }

        foreach (['command', 'path'] as $key) {
            if (isset($arguments[$key]) && \is_string($arguments[$key])) {
                return $arguments[$key];
            }
        }

        // a forge tool: the operation and the number it names, never a title or a body
        if (isset($arguments['operation']) && \is_string($arguments['operation'])) {
            $subject = match (true) {
                \is_int($arguments['number'] ?? null) => ' #'.$arguments['number'],
                \is_int($arguments['job_id'] ?? null) => ' job '.$arguments['job_id'],
                \is_int($arguments['run_id'] ?? null) => ' run '.$arguments['run_id'],
                default => '',
            };

            return $arguments['operation'].$subject;
        }

        if (isset($arguments['task_id']) && \is_string($arguments['task_id'])) {
            return 'task '.$arguments['task_id'];
        }

        return null;
    }

    /**
     * What the audit trail records: {@see describe()}, except that a batch of moves lists every pair, so
     * that `audit.jsonl` still says where each file went. Paths only, never content.
     *
     * @param array<string, mixed> $arguments
     */
    public static function auditTarget(array $arguments): ?string
    {
        if (isset($arguments['paths']) && \is_array($arguments['paths'])) {
            return implode('; ', array_filter($arguments['paths'], '\is_string'));
        }

        if (!isset($arguments['moves']) || !\is_array($arguments['moves'])) {
            return self::describe($arguments);
        }

        $pairs = [];
        foreach ($arguments['moves'] as $move) {
            if (!\is_array($move) || !isset($move['from']) || !\is_string($move['from'])) {
                continue;
            }

            $to = isset($move['to']) && \is_string($move['to']) ? $move['to'] : (isset($move['into']) && \is_string($move['into']) ? rtrim($move['into'], '/').'/'.basename($move['from']) : '?');
            $pairs[] = $move['from'].' → '.$to;
        }

        return implode('; ', $pairs);
    }

    /**
     * The paths a write tool changed, as the model named them.
     *
     * @param array<string, mixed> $arguments
     *
     * @return list<string>
     */
    public static function files(string $toolName, array $arguments): array
    {
        $keys = match ($toolName) {
            'fs_write', 'fs_edit', 'fs_delete' => ['path'],
            'fs_move' => ['from', 'to'],
            default => [],
        };

        $files = [];
        if ('fs_delete' === $toolName && isset($arguments['paths']) && \is_array($arguments['paths'])) {
            return array_values(array_filter($arguments['paths'], '\is_string'));
        }

        if ('fs_move' === $toolName && isset($arguments['moves']) && \is_array($arguments['moves'])) {
            foreach ($arguments['moves'] as $move) {
                if (\is_array($move) && isset($move['to']) && \is_string($move['to'])) {
                    $files[] = $move['to'];
                } elseif (\is_array($move) && isset($move['into']) && \is_string($move['into'])) {
                    $files[] = $move['into'];
                }
            }

            return array_values(array_unique($files));
        }

        if ('fs_edit' === $toolName && isset($arguments['files']) && \is_array($arguments['files'])) {
            foreach ($arguments['files'] as $file) {
                if (\is_array($file) && \is_string($file['path'] ?? null)) {
                    $files[] = $file['path'];
                }
            }

            return array_values(array_unique($files));
        }

        foreach ($keys as $key) {
            if (isset($arguments[$key]) && \is_string($arguments[$key])) {
                $files[] = $arguments[$key];
            }
        }

        return $files;
    }

    /**
     * @return ?array{added: int, removed: int}
     */
    public static function changes(string $toolName, string $output): ?array
    {
        if (!\in_array($toolName, ['fs_write', 'fs_edit'], true)) {
            return null;
        }

        $data = json_decode($output, true);
        if (!\is_array($data) || !\is_int($data['added'] ?? null) || !\is_int($data['removed'] ?? null)) {
            return null;
        }

        return ['added' => $data['added'], 'removed' => $data['removed']];
    }

    public static function summarize(string $toolName, ToolCallResult $result, AuditDecision $decision): string
    {
        return match ($decision) {
            AuditDecision::RefusedPolicy, AuditDecision::RefusedNoApproval => 'refused: '.self::firstLine($result->text),
            AuditDecision::Error => 'error: '.self::firstLine($result->text),
            AuditDecision::Executed => self::describeOutput($toolName, $result->text),
        };
    }

    private static function describeOutput(string $toolName, string $output): string
    {
        $data = json_decode($output, true);
        if (!\is_array($data)) {
            return self::bytes(\strlen($output));
        }

        if ('shell_run' === $toolName && isset($data['task_id']) && \is_string($data['task_id'])) {
            return 'background · task '.$data['task_id'];
        }

        return match ($toolName) {
            'fs_read' => self::count($data['total_lines'] ?? null, 'line'),
            'fs_list' => self::count(\is_array($data['entries'] ?? null) ? \count($data['entries']) : null, 'entry', 'entries'),
            'fs_search' => self::count(\is_array($data['results'] ?? null) ? \count($data['results']) : null, 'match', 'matches'),
            'fs_info' => self::count(\is_array($data['files'] ?? null) ? \count($data['files']) : null, 'file'),
            'fs_glob' => self::count(\is_array($data['files'] ?? null) ? \count($data['files']) : null, 'file'),
            'fs_edit' => (\is_int($data['files_changed'] ?? null) ? \sprintf('%d files, ', $data['files_changed']) : '').self::count($data['replacements'] ?? null, 'replacement').self::delta($data),
            'ask_user' => self::count($data['questions'] ?? null, 'question'),
            'plan_propose' => 'plan proposed',
            'todo_write' => self::count($data['tasks'] ?? null, 'task'),
            'fs_move' => \is_int($data['moved'] ?? null) ? \sprintf('%d moved', $data['moved']) : 'moved',
            'fs_delete' => \is_int($data['deleted'] ?? null) ? \sprintf('%d %s', $data['deleted'], true === ($data['trashed'] ?? false) ? 'sent to the Trash' : 'deleted') : 'deleted',
            'fs_write' => self::bytes(\is_int($data['bytes_written'] ?? null) ? $data['bytes_written'] : 0).' written'.self::delta($data),
            'shell_output', 'shell_kill' => self::describeTask($data),
            'forge_read', 'forge_write' => self::describeForge($data),
            'shell_run', 'shell_read' => 'exit '.(\is_int($data['exit_code'] ?? null) ? $data['exit_code'] : '?').(($data['timed_out'] ?? false) ? ' (timed out)' : ''),
            default => self::bytes(\strlen($output)),
        };
    }

    /**
     * @param array<mixed> $data
     */
    private static function describeForge(array $data): string
    {
        foreach (['pull_requests' => 'pull request', 'issues' => 'issue', 'runs' => 'run'] as $key => $noun) {
            if (\is_array($data[$key] ?? null)) {
                return self::count(\count($data[$key]), $noun);
            }
        }

        return match (true) {
            \is_array($data['checks'] ?? null) && \is_string($data['state'] ?? null) => \sprintf('%s · %s', $data['state'], self::count(\count($data['checks']), 'check')),
            \is_string($data['log'] ?? null) => self::bytes(\strlen($data['log'])),
            \is_int($data['number'] ?? null) => '#'.$data['number'],
            default => 'done',
        };
    }

    /**
     * @param array<mixed> $data
     */
    private static function describeTask(array $data): string
    {
        $status = \is_string($data['status'] ?? null) ? $data['status'] : '?';
        $printed = \is_string($data['output'] ?? null) && '' !== $data['output'] ? ' · '.self::bytes(\strlen($data['output'])) : '';

        return match ($status) {
            'exited' => 'exit '.(\is_int($data['exit_code'] ?? null) ? $data['exit_code'] : '?').$printed,
            default => $status.$printed,
        };
    }

    /**
     * @param array<mixed> $data
     */
    private static function delta(array $data): string
    {
        return \is_int($data['added'] ?? null) && \is_int($data['removed'] ?? null) ? \sprintf(' (+%d −%d)', $data['added'], $data['removed']) : '';
    }

    private static function count(mixed $n, string $singular, ?string $plural = null): string
    {
        if (!\is_int($n)) {
            return 'done';
        }

        return \sprintf('%d %s', $n, 1 === $n ? $singular : ($plural ?? $singular.'s'));
    }

    private static function bytes(int $n): string
    {
        return \sprintf('%d %s', $n, 1 === $n ? 'byte' : 'bytes');
    }

    private static function firstLine(string $text): string
    {
        $line = trim(strtok($text, "\n") ?: '');

        return mb_strlen($line) > self::MAX_ERROR_LENGTH ? mb_substr($line, 0, self::MAX_ERROR_LENGTH - 1).'…' : $line;
    }
}

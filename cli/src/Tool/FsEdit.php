<?php

declare(strict_types=1);

namespace Ada\Cli\Tool;

use Ada\Cli\Policy\PathGuard;
use Ada\Cli\Support\UnifiedDiff;
use Ada\Cli\Tool\Undo\UndoableToolInterface;
use Ada\Cli\Tool\Undo\UndoEntry;
use Ada\Cli\Tool\Undo\UndoKind;

/**
 * `fs_edit` — replaces exact pieces of an existing file, one edit or several in a single call. Never
 * read-only, so a human always approves it, and the approval card (Ada\Cli\Tui\ApprovalCard) renders
 * the same {@see editsFrom()} and {@see applyAll()} the tool runs, from the same raw arguments, so the
 * diff shown is the one that gets written.
 */
final class FsEdit implements LocalToolInterface, UndoableToolInterface
{
    private const int MAX_BYTES = 1_000_000;
    private const int MAX_DIFF_CHARS = 4000;
    public const int MAX_EDITS = 20;
    public const int MAX_FILES = 10;
    private const int MIN_DIFF_CHARS_PER_FILE = 600;

    public function __construct(private readonly PathGuard $pathGuard)
    {
    }

    public function name(): string
    {
        return 'fs_edit';
    }

    public function title(): string
    {
        return 'Edit a file';
    }

    public function description(): string
    {
        return 'Replaces exact pieces of an existing text file, relative to the workspace root. Give "old_string" and "new_string" for one '
            .'change, or "edits" for several changes to the same file in one call (applied in order, all or nothing). An "old_string" must '
            .'appear exactly once (include enough surrounding lines to make it unique), or set replace_all. Read the file first. '
            .'A change that spans several files goes in one call with "files": the user approves it once and it is applied to all of them or to none. '
            .'Always asks for approval.';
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
                'path' => ['type' => 'string', 'description' => 'Path relative to the workspace root. Not with "files".'],
                'files' => [
                    'type' => 'array',
                    'description' => \sprintf('One change across several files (2 to %d), instead of "path": each item names its "path" and carries either "old_string"/"new_string" or "edits". Nothing is written unless every edit of every file applies.', self::MAX_FILES),
                    'items' => [
                        'type' => 'object',
                        'properties' => [
                            'path' => ['type' => 'string', 'description' => 'Path relative to the workspace root.'],
                            'old_string' => ['type' => 'string', 'description' => 'The exact text to replace.'],
                            'new_string' => ['type' => 'string', 'description' => 'The text to put in its place.'],
                            'replace_all' => ['type' => 'boolean', 'default' => false],
                            'edits' => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => ['old_string' => ['type' => 'string'], 'new_string' => ['type' => 'string'], 'replace_all' => ['type' => 'boolean', 'default' => false]], 'required' => ['old_string', 'new_string']]],
                        ],
                        'required' => ['path'],
                    ],
                ],
                'old_string' => ['type' => 'string', 'description' => 'The exact text to replace, whitespace and indentation included. Not with "edits".'],
                'new_string' => ['type' => 'string', 'description' => 'The text to put in its place. Not with "edits".'],
                'replace_all' => ['type' => 'boolean', 'description' => 'Replace every occurrence instead of requiring a single one. Not with "edits".', 'default' => false],
                'edits' => [
                    'type' => 'array',
                    'description' => \sprintf('Several changes to this file (1 to %d), applied in order: each "old_string" is looked up in the text the previous edits produced. If one fails, nothing is written.', self::MAX_EDITS),
                    'items' => [
                        'type' => 'object',
                        'properties' => [
                            'old_string' => ['type' => 'string', 'description' => 'The exact text to replace.'],
                            'new_string' => ['type' => 'string', 'description' => 'The text to put in its place.'],
                            'replace_all' => ['type' => 'boolean', 'description' => 'Replace every occurrence instead of requiring a single one.', 'default' => false],
                        ],
                        'required' => ['old_string', 'new_string'],
                    ],
                ],
            ],
            // "path", or "files": the call says which
            'required' => [],
        ];
    }

    /**
     * @throws ToolCallException when the edit cannot be applied unambiguously
     */
    public static function apply(string $before, string $old, string $new, bool $replaceAll): string
    {
        if ('' === $old) {
            throw ToolCallException::because('"old_string" must not be empty (use fs_write to create a file).');
        }

        if ($old === $new) {
            throw ToolCallException::because('"old_string" and "new_string" are identical: nothing to change.');
        }

        // fs_read shows no carriage return: text copied from it is given the file's own line endings
        // (a file of mixed endings keeps the text as given where that is what its lines hold)
        if (str_contains($before, "\r\n") && !str_contains($old, "\r")) {
            $converted = str_replace("\n", "\r\n", $old);
            if ($converted === $old || str_contains($before, $converted) || !str_contains($before, $old)) {
                $old = $converted;
                $new = str_replace("\n", "\r\n", str_replace("\r\n", "\n", $new));
            }
        }

        $occurrences = substr_count($before, $old);
        if (0 === $occurrences) {
            throw ToolCallException::because('"old_string" was not found in the file. '.self::whyNotFound($before, $old));
        }

        if ($occurrences > 1 && !$replaceAll) {
            throw ToolCallException::because(\sprintf('"old_string" appears %d times. Add surrounding lines to make it unique, or set replace_all.', $occurrences));
        }

        return str_replace($old, $new, $before);
    }

    // what a model most often got wrong, so that its next call differs from this one
    private static function whyNotFound(string $before, string $old): string
    {
        $oldLines = explode("\n", str_replace("\r\n", "\n", $old));

        if ([] === array_filter($oldLines, static fn (string $line): bool => 1 !== preg_match('/^\s*\d+\t/', $line))) {
            return 'It starts each line with the line number fs_read shows: pass the text alone, without the number and the tab.';
        }

        $trimmed = array_map(trim(...), $oldLines);
        $fileLines = array_map(trim(...), explode("\n", str_replace("\r\n", "\n", $before)));
        $count = \count($trimmed);
        for ($start = 0; $start <= \count($fileLines) - $count; ++$start) {
            if (\array_slice($fileLines, $start, $count) === $trimmed) {
                return \sprintf('The same text is at line%s, with other spaces or indentation: read %s again and copy %s exactly.', 1 === $count ? ' '.($start + 1) : \sprintf('s %d-%d', $start + 1, $start + $count), 1 === $count ? 'that line' : 'those lines', 1 === $count ? 'it' : 'them');
            }
        }

        $first = array_find($trimmed, static fn (string $line): bool => '' !== $line);
        $at = null === $first ? false : array_search($first, $fileLines, true);

        return false === $at
            ? 'Read the file again and copy the text exactly, indentation included.'
            : \sprintf('Its first line is at line %d, but what follows differs: read from there again and copy the text exactly.', $at + 1);
    }

    /**
     * The edits a call asks for: the single old/new pair, or the "edits" list, never both.
     *
     * @param array<string, mixed> $arguments
     *
     * @return list<array{old_string: string, new_string: string, replace_all: bool}>
     *
     * @throws ToolCallException
     */
    public static function editsFrom(array $arguments): array
    {
        $single = isset($arguments['old_string']) || isset($arguments['new_string']) || isset($arguments['replace_all']);

        if (!isset($arguments['edits'])) {
            if (!isset($arguments['old_string'], $arguments['new_string'])) {
                throw ToolCallException::because('"old_string" and "new_string" are required, or pass "edits".');
            }

            return [self::edit($arguments)];
        }

        if ($single) {
            throw ToolCallException::because('Pass either "old_string"/"new_string" or "edits", not both.');
        }

        $edits = $arguments['edits'];
        if (!\is_array($edits) || !array_is_list($edits) || [] === $edits) {
            throw ToolCallException::because('"edits" must be a non-empty list.');
        }

        if (\count($edits) > self::MAX_EDITS) {
            throw ToolCallException::because(\sprintf('At most %d edits per call; split the rest into another call.', self::MAX_EDITS));
        }

        $normalized = [];
        foreach ($edits as $i => $edit) {
            if (!\is_array($edit) || !isset($edit['old_string'], $edit['new_string'])) {
                throw ToolCallException::because(\sprintf('edit #%d needs "old_string" and "new_string".', $i + 1));
            }

            $normalized[] = self::edit($edit);
        }

        return $normalized;
    }

    /**
     * The files a call changes and the edits of each: the one "path", or the "files" list, never both.
     *
     * @param array<string, mixed> $arguments
     *
     * @return non-empty-list<array{path: string, edits: list<array{old_string: string, new_string: string, replace_all: bool}>}>
     *
     * @throws ToolCallException
     */
    public static function filesFrom(array $arguments): array
    {
        if (!isset($arguments['files'])) {
            $path = isset($arguments['path']) && \is_string($arguments['path']) && '' !== $arguments['path'] ? $arguments['path'] : throw ToolCallException::because('"path" is required (or "files" for a change across several files).');

            return [['path' => $path, 'edits' => self::editsFrom($arguments)]];
        }

        if ([] !== array_intersect(array_keys($arguments), ['path', 'old_string', 'new_string', 'replace_all', 'edits'])) {
            throw ToolCallException::because('With "files", each file carries its own "path" and edits: pass nothing else beside it.');
        }

        $files = $arguments['files'];
        if (!\is_array($files) || !array_is_list($files) || [] === $files) {
            throw ToolCallException::because('"files" must be a non-empty list.');
        }
        if (\count($files) > self::MAX_FILES) {
            throw ToolCallException::because(\sprintf('At most %d files per call; split the rest into another call.', self::MAX_FILES));
        }

        $normalized = [];
        foreach ($files as $i => $file) {
            if (!\is_array($file) || !\is_string($file['path'] ?? null) || '' === $file['path']) {
                throw ToolCallException::because(\sprintf('file #%d needs a "path".', $i + 1));
            }
            if (isset($normalized[$file['path']])) {
                throw ToolCallException::because(\sprintf('"%s" is listed twice: put all its changes in one item, as "edits".', $file['path']));
            }

            try {
                $normalized[$file['path']] = ['path' => $file['path'], 'edits' => self::editsFrom($file)];
            } catch (ToolCallException $e) {
                throw ToolCallException::because(\sprintf('"%s": %s', $file['path'], $e->getMessage()));
            }
        }

        return array_values($normalized);
    }

    /**
     * @param list<array{old_string: string, new_string: string, replace_all: bool}> $edits
     *
     * @return array{content: string, replacements: int}
     *
     * @throws ToolCallException naming the failing edit, nothing being written by the caller
     */
    public static function applyAll(string $before, array $edits): array
    {
        $content = $before;
        $replacements = 0;

        foreach ($edits as $i => $edit) {
            try {
                $replacements += $edit['replace_all'] ? substr_count($content, $edit['old_string']) : 1;
                $content = self::apply($content, $edit['old_string'], $edit['new_string'], $edit['replace_all']);
            } catch (ToolCallException $e) {
                if (1 === \count($edits)) {
                    throw $e;
                }

                throw ToolCallException::because(\sprintf('edit #%d: %s%s', $i + 1, $e->getMessage(), $i > 0 ? \sprintf(' (after applying edits #1-%d)', $i) : ''));
            }
        }

        return ['content' => $content, 'replacements' => $replacements];
    }

    /**
     * @param array<array-key, mixed> $edit
     *
     * @return array{old_string: string, new_string: string, replace_all: bool}
     */
    private static function edit(array $edit): array
    {
        return [
            'old_string' => (string) $edit['old_string'],
            'new_string' => (string) $edit['new_string'],
            'replace_all' => true === ($edit['replace_all'] ?? false),
        ];
    }

    public function snapshot(array $arguments): array
    {
        $entries = [];
        foreach (self::filesFrom($arguments) as $file) {
            $resolved = $this->pathGuard->resolve($file['path']);
            if (is_link($resolved) || !is_file($resolved)) {
                continue;
            }

            if (filesize($resolved) > self::MAX_BYTES) {
                $entries[] = UndoEntry::irreversible($file['path'], 'too large to have been kept');

                continue;
            }

            $before = (string) file_get_contents($resolved);
            $entries[] = new UndoEntry(UndoKind::Write, $file['path'], $before, self::applyAll($before, $file['edits'])['content'], fileperms($resolved) & 0777);
        }

        return $entries;
    }

    public function call(array $arguments): string
    {
        $files = self::filesFrom($arguments);
        $several = isset($arguments['files']);

        // every file is read and every edit applied in memory before the first write: all or nothing
        $plans = [];
        foreach ($files as $file) {
            $path = $file['path'];
            $resolved = $this->pathGuard->resolve($path);

            // see FsWrite: a symlink swapped in after resolve() must not redirect the read below
            if (is_link($resolved)) {
                throw ToolCallException::because(\sprintf('"%s" is a symlink; refusing to edit through it.', $path));
            }

            if (!is_file($resolved)) {
                throw ToolCallException::because(\sprintf('"%s" is not a file. Use fs_write to create one.', $path));
            }

            if (filesize($resolved) > self::MAX_BYTES) {
                throw ToolCallException::because(\sprintf('Refusing to edit a file larger than %d bytes%s.', self::MAX_BYTES, $several ? \sprintf(' ("%s")', $path) : ''));
            }

            // `a.php` and `./a.php`: the second write would silently undo the first
            if (\in_array($resolved, array_column($plans, 'resolved'), true)) {
                throw ToolCallException::because(\sprintf('"%s" is listed twice: put all its changes in one item, as "edits".', $path));
            }

            $before = (string) file_get_contents($resolved);
            try {
                ['content' => $after, 'replacements' => $replacements] = self::applyAll($before, $file['edits']);
            } catch (ToolCallException $e) {
                throw $several ? ToolCallException::because(\sprintf('"%s": %s Nothing was written.', $path, $e->getMessage())) : $e;
            }

            $plans[] = ['path' => $path, 'resolved' => $resolved, 'before' => $before, 'after' => $after, 'replacements' => $replacements, 'edits' => \count($file['edits']), 'mode' => fileperms($resolved) & 0777];
        }

        foreach ($plans as $index => $plan) {
            try {
                AtomicFileWriter::write($plan['resolved'], $plan['after'], $plan['path'], $plan['mode']);
            } catch (\Throwable $e) {
                // the files already written go back to what they held: a change across files is not left half done
                foreach (\array_slice($plans, 0, $index) as $written) {
                    try {
                        AtomicFileWriter::write($written['resolved'], $written['before'], $written['path'], $written['mode']);
                    } catch (\Throwable) {
                    }
                }

                throw $e;
            }
        }

        $budget = max(self::MIN_DIFF_CHARS_PER_FILE, intdiv(self::MAX_DIFF_CHARS, \count($plans)));
        $reports = [];
        foreach ($plans as $plan) {
            $diff = UnifiedDiff::compute($plan['before'], $plan['after'], $budget);
            ['added' => $added, 'removed' => $removed] = UnifiedDiff::countChanges($plan['before'], $plan['after']);
            $reports[] = [
                'path' => $plan['path'],
                'replacements' => $plan['replacements'],
                'edits_applied' => $plan['edits'],
                'added' => $added,
                'removed' => $removed,
                'diff' => $diff,
                'truncated' => \strlen($diff) >= $budget,
            ];
        }

        if (!$several) {
            return ToolOutput::encode($reports[0]);
        }

        return ToolOutput::encode([
            'files' => $reports,
            'files_changed' => \count($reports),
            'replacements' => array_sum(array_column($reports, 'replacements')),
            'added' => array_sum(array_column($reports, 'added')),
            'removed' => array_sum(array_column($reports, 'removed')),
        ]);
    }
}

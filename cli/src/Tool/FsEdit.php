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
                'path' => ['type' => 'string', 'description' => 'Path relative to the workspace root.'],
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
            'required' => ['path'],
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
        if (str_contains($before, "\r\n") && !str_contains($old, "\r")) {
            $old = str_replace("\n", "\r\n", $old);
            $new = str_replace("\n", "\r\n", str_replace("\r\n", "\n", $new));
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
        $path = (string) ($arguments['path'] ?? '');
        $resolved = $this->pathGuard->resolve($path);
        if ('' === $path || is_link($resolved) || !is_file($resolved)) {
            return [];
        }

        if (filesize($resolved) > self::MAX_BYTES) {
            return [UndoEntry::irreversible($path, 'too large to have been kept')];
        }

        $before = (string) file_get_contents($resolved);
        $after = self::applyAll($before, self::editsFrom($arguments))['content'];

        return [new UndoEntry(UndoKind::Write, $path, $before, $after, fileperms($resolved) & 0777)];
    }

    public function call(array $arguments): string
    {
        $path = isset($arguments['path']) ? (string) $arguments['path'] : throw ToolCallException::because('"path" is required.');
        $edits = self::editsFrom($arguments);

        $resolved = $this->pathGuard->resolve($path);

        // see FsWrite: a symlink swapped in after resolve() must not redirect the read below
        if (is_link($resolved)) {
            throw ToolCallException::because(\sprintf('"%s" is a symlink; refusing to edit through it.', $path));
        }

        if (!is_file($resolved)) {
            throw ToolCallException::because(\sprintf('"%s" is not a file. Use fs_write to create one.', $path));
        }

        if (filesize($resolved) > self::MAX_BYTES) {
            throw ToolCallException::because(\sprintf('Refusing to edit a file larger than %d bytes.', self::MAX_BYTES));
        }

        $before = (string) file_get_contents($resolved);
        ['content' => $after, 'replacements' => $replacements] = self::applyAll($before, $edits);

        AtomicFileWriter::write($resolved, $after, $path, fileperms($resolved) & 0777);

        $diff = UnifiedDiff::compute($before, $after, self::MAX_DIFF_CHARS);
        ['added' => $added, 'removed' => $removed] = UnifiedDiff::countChanges($before, $after);

        return ToolOutput::encode([
            'path' => $path,
            'replacements' => $replacements,
            'edits_applied' => \count($edits),
            'added' => $added,
            'removed' => $removed,
            'diff' => $diff,
            'truncated' => \strlen($diff) >= self::MAX_DIFF_CHARS,
        ]);
    }
}

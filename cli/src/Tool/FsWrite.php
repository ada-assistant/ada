<?php

declare(strict_types=1);

namespace Ada\Cli\Tool;

use Ada\Cli\Policy\PathGuard;
use Ada\Cli\Support\UnifiedDiff;
use Ada\Cli\Tool\Undo\UndoableToolInterface;
use Ada\Cli\Tool\Undo\UndoEntry;
use Ada\Cli\Tool\Undo\UndoKind;

/**
 * `fs_write` — never read-only, so the server always asks a human first. Reports a unified diff so the tool's own result (like the TUI's approval
 * card, computed from the same raw arguments before the write ever runs) shows exactly what
 * changed.
 */
final class FsWrite implements LocalToolInterface, UndoableToolInterface
{
    public const int MAX_BYTES = 1_000_000;
    private const int MAX_DIFF_CHARS = 4000;

    public function __construct(private readonly PathGuard $pathGuard)
    {
    }

    public function name(): string
    {
        return 'fs_write';
    }

    public function title(): string
    {
        return 'Write a file';
    }

    public function description(): string
    {
        return 'Creates a text file, or replaces a whole one, relative to the workspace root. To change part of an existing file use fs_edit. Always asks for approval.';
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
                'content' => ['type' => 'string', 'description' => 'The full new content of the file.'],
                'create_dirs' => ['type' => 'boolean', 'description' => 'Create missing parent directories.', 'default' => false],
            ],
            'required' => ['path', 'content'],
        ];
    }

    public function snapshot(array $arguments): array
    {
        $path = (string) ($arguments['path'] ?? '');
        if ('' === $path || !isset($arguments['content'])) {
            return [];
        }

        $resolved = $this->pathGuard->resolve($path);
        if (is_link($resolved) || (file_exists($resolved) && !is_file($resolved))) {
            return [];
        }

        if (!is_file($resolved)) {
            return [new UndoEntry(UndoKind::Write, $path, null, (string) $arguments['content'], createdDirs: FsMove::missingDirsOf([$resolved], $this->pathGuard))];
        }

        if (filesize($resolved) > self::MAX_BYTES) {
            return [UndoEntry::irreversible($path, 'too large to have been kept')];
        }

        return [new UndoEntry(UndoKind::Write, $path, (string) file_get_contents($resolved), (string) $arguments['content'], fileperms($resolved) & 0777)];
    }

    public function call(array $arguments): string
    {
        $path = isset($arguments['path']) ? (string) $arguments['path'] : throw ToolCallException::because('"path" is required.');
        $content = isset($arguments['content']) ? (string) $arguments['content'] : throw ToolCallException::because('"content" is required.');
        $createDirs = (bool) ($arguments['create_dirs'] ?? false);

        if (\strlen($content) > self::MAX_BYTES) {
            throw ToolCallException::because(\sprintf('Refusing to write more than %d bytes in one call.', self::MAX_BYTES));
        }

        $resolved = $this->pathGuard->resolve($path);

        // rename() below replaces a symlink entry rather than following it (POSIX semantics), so
        // a leaf symlink can never redirect the *write* outside the root — but is_file()/
        // file_get_contents() just below, computing the "before" side of the diff, do follow one.
        // PathGuard::resolve() already follows and rejects a symlink that exists at resolve time
        // (realpath() dereferences it before its containment check runs), so $resolved here is
        // never itself the original symlink — this guards the narrower window realpath() cannot
        // cover: the target being swapped for a symlink *after* resolve() returned but before the
        // read just below. A TOCTOU race against a concurrent local process, not reproducible with
        // a pre-existing symlink.
        if (is_link($resolved)) {
            throw ToolCallException::because(\sprintf('"%s" is a symlink; refusing to write through it.', $path));
        }

        $dir = \dirname($resolved);

        if (!is_dir($dir)) {
            if (!$createDirs) {
                throw ToolCallException::because(\sprintf('Parent directory of "%s" does not exist; pass create_dirs=true to create it.', $path));
            }

            if (!mkdir($dir, 0755, true) && !is_dir($dir)) {
                throw ToolCallException::because(\sprintf('Could not create the parent directory of "%s".', $path));
            }
        }

        $exists = is_file($resolved);
        $before = $exists ? (string) file_get_contents($resolved) : '';

        AtomicFileWriter::write($resolved, $content, $path, $exists ? fileperms($resolved) & 0777 : null);

        $diff = UnifiedDiff::compute($before, $content, self::MAX_DIFF_CHARS);
        ['added' => $added, 'removed' => $removed] = UnifiedDiff::countChanges($before, $content);

        return ToolOutput::encode([
            'path' => $path,
            'bytes_written' => \strlen($content),
            'added' => $added,
            'removed' => $removed,
            'diff' => $diff,
            'truncated' => \strlen($diff) >= self::MAX_DIFF_CHARS,
        ]);
    }
}

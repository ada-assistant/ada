<?php

declare(strict_types=1);

namespace Ada\Cli\Tool\Undo;

use Ada\Cli\Policy\PathGuard;
use Ada\Cli\Policy\PathRefusedException;
use Ada\Cli\Tool\AtomicFileWriter;
use Ada\Cli\Tool\ToolCallException;
use Ada\Cli\Tool\Trash;

/**
 * The write tools' undo stack, in memory for the life of the process. A group is what one user
 * submission changed (an approval re-submits the message server-side and splits one batch of edits
 * over several turns, so the turn is the wrong unit). The cap is in bytes, not groups: a group is up
 * to a megabyte per file. A process that never opens a group (`-p`) records nothing.
 */
final class TurnSnapshots
{
    public const int MAX_BYTES = 32 * 1024 * 1024;

    public function __construct(private readonly ?Trash $trash = null)
    {
    }

    /** @var list<list<UndoEntry>> */
    private array $groups = [];

    /** @var list<UndoEntry>|null */
    private ?array $current = null;

    /** @var list<UndoEntry> */
    private array $staged = [];

    public function beginGroup(): void
    {
        $this->seal();
        $this->current = [];
        $this->staged = [];
    }

    /**
     * @param list<UndoEntry> $entries
     */
    public function stage(array $entries): void
    {
        $this->staged = $entries;
    }

    /**
     * A hook may have rewritten what a tool just wrote (a formatter): the state `/undo` expects to
     * find is the one on disk once the call is over.
     *
     * @param \Closure(string): ?string $read the current content of a path as the call named it, null when it cannot be read
     */
    public function refreshStaged(\Closure $read): void
    {
        foreach ($this->staged as $i => $entry) {
            if (UndoKind::Write !== $entry->kind || null === $entry->after) {
                continue;
            }

            $current = $read($entry->display);
            if (null !== $current && $current !== $entry->after) {
                $this->staged[$i] = new UndoEntry($entry->kind, $entry->display, $entry->before, $current, $entry->mode, createdDirs: $entry->createdDirs);
            }
        }
    }

    public function commit(): void
    {
        if (null !== $this->current) {
            array_push($this->current, ...$this->staged);
            $this->evict();
        }

        $this->staged = [];
    }

    public function discard(): void
    {
        $this->staged = [];
    }

    /**
     * The paths the next {@see undoLastGroup()} would touch.
     *
     * @return list<string>
     */
    public function lastGroupFiles(): array
    {
        $files = [];
        foreach ($this->peek() as $entry) {
            array_push($files, ...$entry->files());
        }

        return array_values(array_unique($files));
    }

    public function undoLastGroup(PathGuard $pathGuard): UndoReport
    {
        $this->seal();
        $entries = array_pop($this->groups) ?? [];

        $restored = [];
        $skipped = [];
        $deferredDirs = [];
        foreach (array_reverse($entries) as $entry) {
            $reason = $this->restore($entry, $pathGuard);
            if ([] !== $entry->createdDirs) {
                $deferredDirs[] = $entry;
            }

            if (null === $reason) {
                array_push($restored, ...$entry->files());
            } else {
                $skipped[] = [$entry->display, $reason];
            }
        }

        foreach ($deferredDirs as $entry) {
            $this->removeCreatedDirs($entry, $pathGuard);
        }

        return new UndoReport(array_values(array_unique($restored)), $skipped);
    }

    /**
     * @return list<UndoEntry>
     */
    private function peek(): array
    {
        if (null !== $this->current && [] !== $this->current) {
            return $this->current;
        }

        return [] === $this->groups ? [] : $this->groups[array_key_last($this->groups)];
    }

    private function seal(): void
    {
        if (null !== $this->current && [] !== $this->current) {
            $this->groups[] = $this->current;
        }

        $this->current = null;
    }

    private function evict(): void
    {
        $total = static fn (array $group): int => array_sum(array_map(static fn (UndoEntry $e): int => $e->bytes(), $group));
        $size = array_sum(array_map($total, $this->groups)) + $total($this->current ?? []);

        while ($size > self::MAX_BYTES && [] !== $this->groups) {
            $size -= $total((array) array_shift($this->groups));
        }
    }

    /**
     * @return ?string why the entry was left alone, null once it is back
     */
    private function restore(UndoEntry $entry, PathGuard $pathGuard): ?string
    {
        try {
            return match ($entry->kind) {
                UndoKind::Write => $this->restoreWrite($entry, $pathGuard),
                UndoKind::Move => $this->restoreMove($entry, $pathGuard),
                UndoKind::Delete => $this->restoreDelete($entry, $pathGuard),
                UndoKind::Trash => $this->restoreTrash($entry, $pathGuard),
                UndoKind::Irreversible => $entry->reason ?? 'cannot be reverted',
            };
        } catch (PathRefusedException|ToolCallException $e) {
            return $e->getMessage();
        }
    }

    private function restoreWrite(UndoEntry $entry, PathGuard $pathGuard): ?string
    {
        $resolved = $pathGuard->resolve($entry->display);
        if (is_link($resolved)) {
            return 'is a symlink now';
        }

        $current = is_file($resolved) ? (string) file_get_contents($resolved) : null;
        if ($current !== $entry->after) {
            return 'changed since';
        }

        if (null === $entry->before) {
            return @unlink($resolved) ? null : 'could not be deleted';
        }

        AtomicFileWriter::write($resolved, $entry->before, $entry->display, $entry->mode);

        return null;
    }

    private function restoreMove(UndoEntry $entry, PathGuard $pathGuard): ?string
    {
        $source = $pathGuard->resolve($entry->display);
        $target = $pathGuard->resolve((string) $entry->to);

        if (is_link($source) || is_link($target)) {
            return 'is a symlink now';
        }

        if (!file_exists($target)) {
            return 'the moved file is gone';
        }

        if (file_exists($source)) {
            return 'something exists at the original path';
        }

        if (!is_dir(\dirname($source))) {
            return 'the original folder is gone';
        }

        if (!rename($target, $source)) {
            return 'could not be moved back';
        }

        if (null !== $entry->before) {
            AtomicFileWriter::write($target, $entry->before, (string) $entry->to, $entry->mode);
        }

        return null;
    }

    private function removeCreatedDirs(UndoEntry $entry, PathGuard $pathGuard): void
    {
        foreach ($entry->createdDirs as $dir) {
            try {
                $resolved = $pathGuard->resolve($dir);
            } catch (PathRefusedException) {
                continue;
            }

            if (!is_link($resolved) && is_dir($resolved)) {
                @rmdir($resolved);
            }
        }
    }

    private function restoreTrash(UndoEntry $entry, PathGuard $pathGuard): ?string
    {
        $original = $pathGuard->resolve($entry->display);
        $trashed = (string) $entry->to;

        if (null === $this->trash || !$this->trash->owns($trashed)) {
            return 'the Trash is not available';
        }

        if (!file_exists($trashed) && !is_link($trashed)) {
            return 'it is no longer in the Trash';
        }

        if (file_exists($original) || is_link($original)) {
            return 'something exists at the original path';
        }

        if (!is_dir(\dirname($original))) {
            return 'the original folder is gone';
        }

        if (!@rename($trashed, $original)) {
            return 'could not be taken out of the Trash';
        }

        $this->trash->forget($trashed);

        return null;
    }

    private function restoreDelete(UndoEntry $entry, PathGuard $pathGuard): ?string
    {
        $failed = [];
        foreach (array_reverse($entry->tree) as $node) {
            try {
                $resolved = $pathGuard->resolve($node['path']);
                $reason = match ($node['kind']) {
                    'dir' => is_dir($resolved) || @mkdir($resolved, $node['mode'] ?? 0755) ? null : 'a folder could not be recreated',
                    'link' => file_exists($resolved) || is_link($resolved) ? 'a link exists again' : (@symlink((string) $node['target'], $resolved) ? null : 'a link could not be recreated'),
                    default => self::restoreFile($resolved, $node),
                };
            } catch (PathRefusedException|ToolCallException $e) {
                $reason = $e->getMessage();
            }

            if (null !== $reason) {
                $failed[] = $reason;
            }
        }

        return [] === $failed ? null : \sprintf('%d of %d entries not restored (%s)', \count($failed), \count($entry->tree), $failed[0]);
    }

    /**
     * @param array{path: string, kind: 'file'|'dir'|'link', content: ?string, mode: ?int, target: ?string} $node
     */
    private static function restoreFile(string $resolved, array $node): ?string
    {
        if (file_exists($resolved) || is_link($resolved)) {
            return 'a file exists again';
        }

        if (null === $node['content']) {
            return 'too large to have been kept';
        }

        AtomicFileWriter::write($resolved, $node['content'], $node['path'], $node['mode']);

        return null;
    }
}

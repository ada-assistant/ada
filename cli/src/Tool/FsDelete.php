<?php

declare(strict_types=1);

namespace Ada\Cli\Tool;

use Ada\Cli\Policy\PathGuard;
use Ada\Cli\Policy\PathRefusedException;
use Ada\Cli\Tool\Undo\UndoableToolInterface;
use Ada\Cli\Tool\Undo\UndoEntry;
use Ada\Cli\Tool\Undo\UndoKind;

/**
 * `fs_delete` — sends a file or a directory to the Trash (a rename: {@see Trash}), or with `permanent`
 * removes it for good: a file, an empty directory, or (with `recursive`) a directory of at most
 * {@see MAX_ENTRIES} entries. `paths` takes up to {@see MAX_PATHS} of them as one all-or-nothing call.
 * The walk is its own rather than `WorkspaceWalker`: that one hides symlinks, denied paths and `.git`,
 * exactly what a deletion must account for. A symlink is removed as a link, never followed, and a
 * directory holding a denied path is refused whole.
 */
final class FsDelete implements LocalToolInterface, UndoableToolInterface
{
    public const int MAX_ENTRIES = 200;
    public const int MAX_PATHS = 200;

    /** a folder goes to the Trash in one rename, so only the deny-list walk limits it */
    public const int MAX_TRASH_ENTRIES = 5000;
    private const int SNAPSHOT_BUDGET = 8 * 1024 * 1024;

    public function __construct(private readonly PathGuard $pathGuard, private readonly ?Trash $trash = null)
    {
    }

    public function name(): string
    {
        return 'fs_delete';
    }

    public function title(): string
    {
        return 'Delete a file';
    }

    public function description(): string
    {
        return \sprintf(
            'Sends a file or a directory of the workspace to the Trash (recoverable). Pass "paths" for several in one approved call. A non-empty directory needs "recursive". '
            .'"permanent" deletes for good instead, up to %d entries. Always asks for approval.',
            self::MAX_ENTRIES,
        );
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
                'paths' => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => 'Up to '.self::MAX_PATHS.' paths, instead of "path". If one cannot be deleted, none is.'],
                'recursive' => ['type' => 'boolean', 'description' => 'Also delete a non-empty directory with its content.', 'default' => false],
                'permanent' => ['type' => 'boolean', 'description' => 'Delete for good instead of using the Trash.', 'default' => false],
            ],
        ];
    }

    /**
     * What a deletion of `$resolved` removes, children before their directory, the target last.
     *
     * @return list<array{path: string, kind: 'file'|'dir'|'link'}>
     *
     * @throws ToolCallException when the target is the root, holds a denied path, or is too big
     */
    public static function entries(PathGuard $pathGuard, string $resolved, int $limit = self::MAX_ENTRIES): array
    {
        if ($resolved === $pathGuard->root()) {
            throw ToolCallException::because('Refusing to delete the workspace root.');
        }

        $entries = [];
        self::collect($pathGuard, $resolved, $entries, $limit);

        return $entries;
    }

    /**
     * The path as the call names it, with a final symlink kept as the link instead of followed (resolve()
     * would hand back its target, and the deletion would reach it).
     *
     * @throws PathRefusedException
     */
    public static function locate(PathGuard $pathGuard, string $path): string
    {
        $lexical = str_starts_with($path, '/') ? $path : rtrim($pathGuard->base(), '/').'/'.$path;
        $resolved = $pathGuard->resolve($path);
        if (!is_link($lexical) || '' === basename($path) || \in_array(basename($path), ['.', '..'], true)) {
            return $resolved;
        }

        $link = $pathGuard->resolve(\dirname($path)).'/'.basename($path);
        if ($pathGuard->isDenied($link)) {
            throw PathRefusedException::forPath();
        }

        return $link;
    }

    /**
     * Every path of a call, checked but not deleted. A `problem` is why the whole call cannot run.
     *
     * @param array<string, mixed> $arguments
     *
     * @return list<array{path: string, source: ?string, kind: 'file'|'directory'|'link', entries: int, bytes: int, problem: ?string}>
     *
     * @throws ToolCallException when the arguments are not a well-formed call
     */
    public static function plan(PathGuard $pathGuard, array $arguments): array
    {
        $paths = self::pathsFrom($arguments);
        $recursive = true === ($arguments['recursive'] ?? false);
        $limit = true === ($arguments['permanent'] ?? false) ? self::MAX_ENTRIES : self::MAX_TRASH_ENTRIES;

        $plan = [];
        $seen = [];
        foreach ($paths as $path) {
            $item = ['path' => $path, 'source' => null, 'kind' => 'file', 'entries' => 0, 'bytes' => 0, 'problem' => null];
            try {
                $source = self::locate($pathGuard, $path);
                $item['source'] = $source;
                if (!file_exists($source) && !is_link($source)) {
                    $item['problem'] = 'does not exist';
                } else {
                    $item['kind'] = is_link($source) ? 'link' : (is_dir($source) ? 'directory' : 'file');
                    $entries = self::entries($pathGuard, $source, $limit);
                    $item['entries'] = \count($entries);
                    foreach ($entries as $entry) {
                        $item['bytes'] += 'file' === $entry['kind'] ? (int) @filesize($entry['path']) : 0;
                    }

                    if ('directory' === $item['kind'] && \count($entries) > 1 && !$recursive) {
                        $item['problem'] = \sprintf('is not empty (%d entries): recursive is needed', \count($entries) - 1);
                    } elseif (isset($seen[$source])) {
                        $item['problem'] = 'is named twice';
                    }
                }
            } catch (PathRefusedException $e) {
                $item['problem'] = $e->getMessage();
            } catch (ToolCallException $e) {
                $item['problem'] = $e->getMessage();
            }

            if (null !== $item['source']) {
                $seen[$item['source']] = true;
            }

            $plan[] = $item;
        }

        foreach ($plan as $i => $item) {
            $source = $item['source'];
            if (null === $source) {
                continue;
            }
            foreach ($plan as $j => $other) {
                $otherSource = $other['source'];
                if ($i !== $j && null !== $otherSource && $source !== $otherSource && str_starts_with($source.'/', $otherSource.'/') && null === $plan[$i]['problem']) {
                    $plan[$i]['problem'] = 'is inside another path of this call';
                }
            }
        }

        return $plan;
    }

    /**
     * @param array<string, mixed> $arguments
     *
     * @return list<string>
     */
    public static function pathsFrom(array $arguments): array
    {
        if (isset($arguments['paths'])) {
            if (isset($arguments['path'])) {
                throw ToolCallException::because('"path" cannot be combined with "paths".');
            }

            $paths = $arguments['paths'];
            if (!\is_array($paths) || !array_is_list($paths) || [] === $paths || \count($paths) > self::MAX_PATHS) {
                throw ToolCallException::because(\sprintf('"paths" must hold 1 to %d paths.', self::MAX_PATHS));
            }

            foreach ($paths as $path) {
                if (!\is_string($path) || '' === $path) {
                    throw ToolCallException::because('"paths" must hold non-empty strings.');
                }
            }

            return $paths;
        }

        return [isset($arguments['path']) && \is_string($arguments['path']) ? $arguments['path'] : throw ToolCallException::because('"path" or "paths" is required.')];
    }

    /**
     * How many of these files `/undo` will not bring back: the ones snapshot() is too small to keep.
     *
     * @param list<array{path: string, kind: 'file'|'dir'|'link'}> $entries
     */
    public static function lostToUndo(array $entries): int
    {
        $budget = self::SNAPSHOT_BUDGET;
        $lost = 0;
        foreach ($entries as $entry) {
            if ('file' !== $entry['kind']) {
                continue;
            }

            if (self::fitsSnapshot($entry['path'], $budget)) {
                $budget -= (int) filesize($entry['path']);
            } else {
                ++$lost;
            }
        }

        return $lost;
    }

    private static function fitsSnapshot(string $path, int $budget): bool
    {
        return filesize($path) <= min(FsWrite::MAX_BYTES, $budget);
    }

    public function snapshot(array $arguments): array
    {
        if (true !== ($arguments['permanent'] ?? false)) {
            return $this->trashSnapshot($arguments);
        }

        $prefix = $this->pathGuard->root().'/';
        $budget = self::SNAPSHOT_BUDGET;
        $undo = [];

        foreach (self::pathsFrom($arguments) as $path) {
            $resolved = self::locate($this->pathGuard, $path);
            if (!file_exists($resolved) && !is_link($resolved)) {
                continue;
            }

            $tree = [];
            foreach (self::entries($this->pathGuard, $resolved) as $entry) {
                $node = ['path' => substr($entry['path'], \strlen($prefix)), 'kind' => $entry['kind'], 'content' => null, 'mode' => fileperms($entry['path']) & 0777, 'target' => null];
                if ('link' === $entry['kind']) {
                    $node['target'] = (string) readlink($entry['path']);
                } elseif ('file' === $entry['kind'] && self::fitsSnapshot($entry['path'], $budget)) {
                    $node['content'] = (string) file_get_contents($entry['path']);
                    $budget -= \strlen($node['content']);
                }

                $tree[] = $node;
            }

            $undo[] = new UndoEntry(UndoKind::Delete, $path, tree: $tree);
        }

        return $undo;
    }

    /**
     * Nothing is kept for the Trash: the entry only says where each item will be, and `/undo` renames it back.
     *
     * @param array<string, mixed> $arguments
     *
     * @return list<UndoEntry>
     */
    private function trashSnapshot(array $arguments): array
    {
        if (null === $this->trash) {
            return [];
        }

        $paths = [];
        foreach (self::pathsFrom($arguments) as $path) {
            $resolved = self::locate($this->pathGuard, $path);
            if (file_exists($resolved) || is_link($resolved)) {
                $paths[$path] = $resolved;
            }
        }

        $entries = [];
        foreach ($this->trash->plan(array_values($paths)) as $i => $destination) {
            $entries[] = new UndoEntry(UndoKind::Trash, (string) array_keys($paths)[$i], to: $destination);
        }

        return $entries;
    }

    public function call(array $arguments): string
    {
        $permanent = true === ($arguments['permanent'] ?? false);
        if (!$permanent && null === $this->trash) {
            throw ToolCallException::because('The Trash is not available here; pass permanent=true to delete for good.');
        }

        if ($permanent && isset($arguments['paths'])) {
            return $this->callPermanentBatch($arguments);
        }

        if (isset($arguments['paths'])) {
            return $this->callTrash($arguments);
        }

        $path = isset($arguments['path']) ? (string) $arguments['path'] : throw ToolCallException::because('"path" is required.');
        $recursive = true === ($arguments['recursive'] ?? false);

        $resolved = self::locate($this->pathGuard, $path);
        if (!file_exists($resolved) && !is_link($resolved)) {
            throw ToolCallException::because(\sprintf('"%s" does not exist.', $path));
        }

        $entries = self::entries($this->pathGuard, $resolved, $permanent ? self::MAX_ENTRIES : self::MAX_TRASH_ENTRIES);
        if (is_dir($resolved) && !is_link($resolved) && \count($entries) > 1 && !$recursive) {
            throw ToolCallException::because(\sprintf('"%s" is not empty (%d entries). Pass recursive=true to delete it with its content.', $path, \count($entries) - 1));
        }

        if (!$permanent) {
            return $this->callTrash($arguments);
        }

        $deleted = $this->remove($path, $entries);

        return ToolOutput::encode(['path' => $path, 'deleted' => $deleted]);
    }

    /**
     * @param array<string, mixed> $arguments
     */
    private function callTrash(array $arguments): string
    {
        \assert(null !== $this->trash);

        $plan = self::plan($this->pathGuard, $arguments);
        $this->refuseFaulty($plan);

        $done = [];
        $deleted = 0;
        try {
            foreach ($plan as $item) {
                $source = (string) $item['source'];
                // a link swapped in after the plan must not send its target to the Trash instead
                if (is_link($source) !== ('link' === $item['kind'])) {
                    throw ToolCallException::because(\sprintf('"%s" changed while it was being deleted.', $item['path']));
                }

                $done[] = [$source, $this->trash->put($source)];
                $deleted += $item['entries'];
            }
        } catch (ToolCallException $e) {
            $stuck = 0;
            foreach (array_reverse($done) as [$source, $trashed]) {
                if (@rename($trashed, $source)) {
                    $this->trash->forget($trashed);
                } else {
                    ++$stuck;
                }
            }

            throw ToolCallException::because(rtrim($e->getMessage(), '.').'. '.(0 === $stuck ? 'Nothing was deleted.' : \sprintf('%d items already in the Trash could not be put back; look in the Trash.', $stuck)));
        }

        return ToolOutput::encode(isset($arguments['paths'])
            ? ['paths' => \count($plan), 'deleted' => $deleted, 'trashed' => true]
            : ['path' => $plan[0]['path'], 'deleted' => $deleted, 'trashed' => true]);
    }

    /**
     * @param array<string, mixed> $arguments
     */
    private function callPermanentBatch(array $arguments): string
    {
        $plan = self::plan($this->pathGuard, $arguments);
        $this->refuseFaulty($plan);

        $deleted = 0;
        foreach ($plan as $item) {
            $deleted += $this->remove($item['path'], self::entries($this->pathGuard, (string) $item['source']));
        }

        return ToolOutput::encode(['paths' => \count($plan), 'deleted' => $deleted]);
    }

    /**
     * @param list<array{path: string, source: ?string, kind: 'file'|'directory'|'link', entries: int, bytes: int, problem: ?string}> $plan
     */
    private function refuseFaulty(array $plan): void
    {
        $faulty = array_values(array_filter($plan, static fn (array $item): bool => null !== $item['problem']));
        if ([] === $faulty) {
            return;
        }

        $lines = array_map(static fn (array $item): string => \sprintf('"%s": %s', $item['path'], $item['problem']), \array_slice($faulty, 0, 10));

        throw ToolCallException::because(\sprintf("Nothing was deleted: %d of %d paths cannot be deleted.\n%s%s", \count($faulty), \count($plan), implode("\n", $lines), \count($faulty) > 10 ? \sprintf(' and %d more', \count($faulty) - 10) : ''));
    }

    /**
     * @param list<array{path: string, kind: 'file'|'dir'|'link'}> $entries
     */
    private function remove(string $path, array $entries): int
    {
        $deleted = 0;
        foreach ($entries as $entry) {
            $removed = 'dir' === $entry['kind'] ? @rmdir($entry['path']) : @unlink($entry['path']);
            if (!$removed) {
                throw ToolCallException::because(\sprintf('Could not delete everything under "%s" (%d of %d entries removed).', $path, $deleted, \count($entries)));
            }

            ++$deleted;
        }

        return $deleted;
    }

    /**
     * @param list<array{path: string, kind: 'file'|'dir'|'link'}> $entries
     */
    private static function collect(PathGuard $pathGuard, string $path, array &$entries, int $limit): void
    {
        if ($pathGuard->isDenied($path)) {
            throw ToolCallException::because('The directory holds a protected path, so it cannot be deleted by this tool.');
        }

        if (\count($entries) >= $limit) {
            throw ToolCallException::because(\sprintf('More than %d entries: too much to delete in one call. Use shell_run if this is really intended.', $limit));
        }

        if (is_link($path)) {
            $entries[] = ['path' => $path, 'kind' => 'link'];

            return;
        }

        if (!is_dir($path)) {
            $entries[] = ['path' => $path, 'kind' => 'file'];

            return;
        }

        foreach (scandir($path) ?: [] as $name) {
            if ('.' !== $name && '..' !== $name) {
                self::collect($pathGuard, $path.'/'.$name, $entries, $limit);
            }
        }

        if (\count($entries) >= $limit) {
            throw ToolCallException::because(\sprintf('More than %d entries: too much to delete in one call. Use shell_run if this is really intended.', $limit));
        }

        $entries[] = ['path' => $path, 'kind' => 'dir'];
    }
}

<?php

declare(strict_types=1);

namespace Ada\Cli\Tool;

use Ada\Cli\Policy\PathGuard;
use Ada\Cli\Policy\PathRefusedException;
use Ada\Cli\Tool\Undo\UndoableToolInterface;
use Ada\Cli\Tool\Undo\UndoEntry;
use Ada\Cli\Tool\Undo\UndoKind;

/**
 * `fs_move` — renames or moves a file or a directory inside the workspace. Both ends go through
 * {@see PathGuard::resolve()}, so the destination cannot be an outside path or a denied name (no way
 * to "create" a `.env` by renaming). Never read-only, and not covered by "approve all file edits":
 * a move breaks imports, so each one is seen — unless the user chose "approve all moves that overwrite nothing"
 * (a session rule, or `--allow-moves` for `-p`), which never covers `overwrite`. `moves` carries up to {@see MAX_MOVES} of them as one
 * approved, all-or-nothing call: {@see plan()} is what the tool runs and what the approval card shows.
 */
final class FsMove implements LocalToolInterface, UndoableToolInterface
{
    public const int MAX_MOVES = 200;

    public function __construct(private readonly PathGuard $pathGuard)
    {
    }

    public function name(): string
    {
        return 'fs_move';
    }

    public function title(): string
    {
        return 'Move a file';
    }

    public function description(): string
    {
        return 'Renames or moves files or directories inside the workspace (paths relative to the root). Refuses to replace '
            .'an existing file unless "overwrite" is set. Pass "moves" to move many in one call. Always asks for approval.';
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
                'from' => ['type' => 'string', 'description' => 'Existing path, relative to the workspace root.'],
                'to' => ['type' => 'string', 'description' => 'New path, relative to the workspace root.'],
                'overwrite' => ['type' => 'boolean', 'description' => 'Replace an existing destination file.', 'default' => false],
                'create_dirs' => ['type' => 'boolean', 'description' => 'Create the missing destination folders.', 'default' => false],
                'moves' => [
                    'type' => 'array',
                    'description' => 'Up to '.self::MAX_MOVES.' moves approved as one; if one cannot be done, nothing moves. Instead of from/to.',
                    'items' => [
                        'type' => 'object',
                        'properties' => [
                            'from' => ['type' => 'string', 'description' => 'Existing path.'],
                            'to' => ['type' => 'string', 'description' => 'Full new path, or "into".'],
                            'into' => ['type' => 'string', 'description' => 'Destination folder; the name is kept.'],
                        ],
                        'required' => ['from'],
                    ],
                ],
            ],
        ];
    }

    public function snapshot(array $arguments): array
    {
        if (isset($arguments['moves'])) {
            $plan = self::plan($this->pathGuard, $arguments);
            $entries = [];
            foreach ($plan as $i => $item) {
                $entries[] = new UndoEntry(UndoKind::Move, $item['from'], to: $item['to'], createdDirs: 0 === $i ? self::missingDirs($plan, $this->pathGuard) : []);
            }

            return $entries;
        }

        $from = (string) ($arguments['from'] ?? '');
        $to = (string) ($arguments['to'] ?? '');
        $target = $this->pathGuard->resolve($to);
        if ('' === $from || !is_file($target) || is_link($target)) {
            return [new UndoEntry(UndoKind::Move, $from, to: $to, createdDirs: self::missingDirsOf([$target], $this->pathGuard))];
        }

        // the file a move overwrites is the one thing a move loses
        if (filesize($target) > FsWrite::MAX_BYTES) {
            return [UndoEntry::irreversible($from, 'it overwrote a file too large to have been kept')];
        }

        return [new UndoEntry(UndoKind::Move, $from, (string) file_get_contents($target), mode: fileperms($target) & 0777, to: $to)];
    }

    /**
     * Every move of a batch, checked but not done. A `problem` is why the whole batch cannot run.
     *
     * @param array<string, mixed> $arguments
     *
     * @return list<array{from: string, to: string, source: ?string, target: ?string, kind: 'file'|'directory', problem: ?string, caseOnly: bool}>
     *
     * @throws ToolCallException when the arguments are not a well-formed batch
     */
    public static function plan(PathGuard $pathGuard, array $arguments): array
    {
        $moves = $arguments['moves'] ?? null;
        if (!\is_array($moves) || !array_is_list($moves) || [] === $moves) {
            throw ToolCallException::because('"moves" must be a non-empty list.');
        }

        if (\count($moves) > self::MAX_MOVES) {
            throw ToolCallException::because(\sprintf('At most %d moves per call; got %d. Split the batch.', self::MAX_MOVES, \count($moves)));
        }

        foreach (['from', 'to', 'overwrite'] as $key) {
            if (isset($arguments[$key])) {
                throw ToolCallException::because(\sprintf('"%s" cannot be combined with "moves".', $key));
            }
        }

        $createDirs = true === ($arguments['create_dirs'] ?? false);
        $plan = [];
        foreach ($moves as $i => $move) {
            if (!\is_array($move) || !isset($move['from']) || !\is_string($move['from']) || '' === $move['from']) {
                throw ToolCallException::because(\sprintf('moves[%d]: "from" is required.', $i));
            }

            $hasTo = isset($move['to']);
            $hasInto = isset($move['into']);
            if ($hasTo === $hasInto || ($hasTo && !\is_string($move['to'])) || ($hasInto && !\is_string($move['into']))) {
                throw ToolCallException::because(\sprintf('moves[%d]: give exactly one of "to" or "into".', $i));
            }

            $plan[] = self::planOne($pathGuard, $move['from'], $hasTo ? $move['to'] : null, $hasInto ? $move['into'] : null, $createDirs);
        }

        return self::checkBatch($plan);
    }

    /**
     * @return array{from: string, to: string, source: ?string, target: ?string, kind: 'file'|'directory', problem: ?string, caseOnly: bool}
     */
    private static function planOne(PathGuard $pathGuard, string $from, ?string $to, ?string $into, bool $createDirs): array
    {
        $item = ['from' => $from, 'to' => $to ?? $from, 'source' => null, 'target' => null, 'kind' => 'file', 'problem' => null, 'caseOnly' => false];

        try {
            $source = $pathGuard->resolve($from);
            if (null === $to) {
                $to = rtrim((string) $into, '/').'/'.basename($source);
                $item['to'] = $to;
            }

            $target = $pathGuard->resolve($to);
        } catch (PathRefusedException $e) {
            $item['problem'] = $e->getMessage();

            return $item;
        }

        $item['source'] = $source;
        $item['target'] = $target;
        $item['kind'] = is_dir($source) ? 'directory' : 'file';

        // lexical, before resolve() followed a final link: a link is never moved, nor its target
        $lexical = str_starts_with($from, '/') ? $from : rtrim($pathGuard->base(), '/').'/'.$from;
        if (is_link($lexical) || is_link($source)) {
            $item['problem'] = 'is a symlink';
        } elseif ($source === $pathGuard->root() || $target === $pathGuard->root()) {
            $item['problem'] = 'the workspace root cannot be moved';
        } elseif (!file_exists($source)) {
            $item['problem'] = 'does not exist';
        } elseif ('directory' === $item['kind'] && str_starts_with($target.'/', $source.'/')) {
            $item['problem'] = 'a folder cannot go into itself';
        } elseif (file_exists($target) || is_link($target)) {
            $a = @stat($source);
            $b = @stat($target);
            $same = false !== $a && false !== $b && $a['ino'] === $b['ino'] && $a['dev'] === $b['dev'];
            if ($same && $source !== $target) {
                $item['caseOnly'] = true;
            } else {
                $item['problem'] = 'the destination already exists';
            }
        }

        if (null === $item['problem'] && 'directory' === $item['kind']) {
            $item['problem'] = match ($pathGuard->denyList()->movingUnprotects($source, $target, $pathGuard->root())) {
                true => 'holds files that are protected by where they are (git internals, credentials): it stays in place',
                null => 'is too large to check for protected files',
                false => null,
            };
        }

        if (null === $item['problem']) {
            $dir = \dirname($target);
            $existing = $dir;
            while (!file_exists($existing) && '/' !== $existing && \dirname($existing) !== $existing) {
                $existing = \dirname($existing);
            }

            if (!is_dir($dir) && !$createDirs) {
                $item['problem'] = 'the destination folder does not exist (create_dirs is off)';
            } elseif (!is_dir($existing)) {
                $item['problem'] = 'the destination folder cannot be created';
            } elseif (false === ($sourceStat = @stat($source)) || false === ($existingStat = @stat($existing)) || $sourceStat['dev'] !== $existingStat['dev']) {
                $item['problem'] = 'the destination is on another volume';
            }
        }

        return $item;
    }

    /**
     * @param list<array{from: string, to: string, source: ?string, target: ?string, kind: 'file'|'directory', problem: ?string, caseOnly: bool}> $plan
     *
     * @return list<array{from: string, to: string, source: ?string, target: ?string, kind: 'file'|'directory', problem: ?string, caseOnly: bool}>
     */
    private static function checkBatch(array $plan): array
    {
        $sources = [];
        $targets = [];
        $seen = [];
        foreach ($plan as $item) {
            if (null !== $item['source']) {
                $sources[$item['source']] = true;
            }
        }

        foreach ($plan as $i => $item) {
            if (null !== $item['problem'] || null === $item['source'] || null === $item['target']) {
                continue;
            }

            $problem = null;
            if (isset($targets[$item['target']])) {
                $problem = 'two moves have the same destination';
            } elseif (isset($seen[$item['source']])) {
                $problem = 'the same source appears twice';
            }

            $targets[$item['target']] = true;
            $seen[$item['source']] = true;

            if (null === $problem && isset($sources[$item['target']]) && $item['target'] !== $item['source']) {
                $problem = 'the destination is the source of another move';
            }

            if (null === $problem) {
                foreach ($plan as $j => $other) {
                    if ($i === $j || null === $other['source'] || null === $other['target']) {
                        continue;
                    }

                    if (str_starts_with($other['source'].'/', $item['source'].'/') || str_starts_with($other['target'].'/', $item['source'].'/')) {
                        $problem = 'it contains another source or destination of this batch';
                        break;
                    }
                }
            }

            $plan[$i]['problem'] = $problem;
        }

        return $plan;
    }

    /**
     * The folders a batch would create, deepest first.
     *
     * @param list<array{from: string, to: string, source: ?string, target: ?string, kind: 'file'|'directory', problem: ?string, caseOnly: bool}> $plan
     *
     * @return list<string> relative to the workspace root where possible
     */
    public static function missingDirs(array $plan, PathGuard $pathGuard): array
    {
        return self::missingDirsOf(array_values(array_filter(array_column($plan, 'target'))), $pathGuard);
    }

    /**
     * @param list<string> $targets resolved paths about to be created
     *
     * @return list<string> the folders they lack, deepest first, relative to the workspace root where possible
     */
    public static function missingDirsOf(array $targets, PathGuard $pathGuard): array
    {
        $missing = [];
        foreach ($targets as $target) {
            for ($dir = \dirname($target); !file_exists($dir) && \dirname($dir) !== $dir; $dir = \dirname($dir)) {
                $missing[$dir] = true;
            }
        }

        $dirs = array_keys($missing);
        usort($dirs, static fn (string $a, string $b): int => substr_count($b, '/') <=> substr_count($a, '/'));
        $root = rtrim($pathGuard->root(), '/').'/';

        return array_map(static fn (string $dir): string => str_starts_with($dir, $root) ? substr($dir, \strlen($root)) : $dir, $dirs);
    }

    public function call(array $arguments): string
    {
        if (isset($arguments['moves'])) {
            return $this->callBatch($arguments);
        }

        $from = isset($arguments['from']) ? (string) $arguments['from'] : throw ToolCallException::because('"from" is required.');
        $to = isset($arguments['to']) ? (string) $arguments['to'] : throw ToolCallException::because('"to" is required.');
        $overwrite = true === ($arguments['overwrite'] ?? false);
        $createDirs = true === ($arguments['create_dirs'] ?? false);

        $source = $this->pathGuard->resolve($from);
        $target = $this->pathGuard->resolve($to);
        $root = $this->pathGuard->root();

        if ($source === $root || $target === $root) {
            throw ToolCallException::because('Refusing to move the workspace root.');
        }

        // resolve() followed a final link: moving it would move what it points at
        $lexical = str_starts_with($from, '/') ? $from : rtrim($this->pathGuard->base(), '/').'/'.$from;
        if (is_link($lexical)) {
            throw ToolCallException::because(\sprintf('"%s" is a symlink: it is not moved, nor what it points at.', $from));
        }

        // see FsWrite: a symlink swapped in after resolve() must not redirect the move
        if (is_link($source) || is_link($target)) {
            throw ToolCallException::because('Refusing to move through a symlink.');
        }

        if (!file_exists($source)) {
            throw ToolCallException::because(\sprintf('"%s" does not exist.', $from));
        }

        $isDirectory = is_dir($source);
        if ($isDirectory && str_starts_with($target.'/', $source.'/')) {
            throw ToolCallException::because(\sprintf('Cannot move "%s" into itself.', $from));
        }

        if ($isDirectory && false !== ($unprotects = $this->pathGuard->denyList()->movingUnprotects($source, $target, $root))) {
            throw ToolCallException::because(\sprintf('"%s" %s.', $from, null === $unprotects ? 'is too large to check for protected files' : 'holds files that are protected by where they are (git internals, credentials): it stays in place'));
        }

        if (file_exists($target)) {
            if (!$overwrite) {
                throw ToolCallException::because(\sprintf('"%s" already exists. Pass overwrite=true to replace a file.', $to));
            }

            if ($isDirectory || is_dir($target)) {
                throw ToolCallException::because(\sprintf('"%s" exists and a directory is involved; overwrite only replaces a file with a file.', $to));
            }
        }

        $dir = \dirname($target);
        if (!is_dir($dir)) {
            if (!$createDirs) {
                throw ToolCallException::because(\sprintf('Parent directory of "%s" does not exist; pass create_dirs=true to create it.', $to));
            }

            if (!mkdir($dir, 0755, true) && !is_dir($dir)) {
                throw ToolCallException::because(\sprintf('Could not create the parent directory of "%s".', $to));
            }
        }

        if (!rename($source, $target)) {
            throw ToolCallException::because(\sprintf('Could not move "%s" to "%s".', $from, $to));
        }

        return ToolOutput::encode([
            'from' => $from,
            'to' => $to,
            'kind' => $isDirectory ? 'directory' : 'file',
        ]);
    }

    /**
     * @param array<string, mixed> $arguments
     */
    private function callBatch(array $arguments): string
    {
        $plan = self::plan($this->pathGuard, $arguments);
        $faulty = array_values(array_filter($plan, static fn (array $item): bool => null !== $item['problem']));
        if ([] !== $faulty) {
            $lines = array_map(static fn (array $item): string => \sprintf('"%s": %s', $item['from'], $item['problem']), \array_slice($faulty, 0, 10));
            $more = \count($faulty) > 10 ? \sprintf(' and %d more', \count($faulty) - 10) : '';

            throw ToolCallException::because(\sprintf("Nothing was moved: %d of %d moves cannot be done.\n%s%s", \count($faulty), \count($plan), implode("\n", $lines), $more));
        }

        $created = [];
        $done = [];
        try {
            foreach (array_reverse(self::missingDirs($plan, $this->pathGuard)) as $relative) {
                $dir = $this->pathGuard->resolve($relative);
                if (!is_dir($dir) && !@mkdir($dir, 0755) && !is_dir($dir)) {
                    throw ToolCallException::because(\sprintf('Could not create the folder "%s".', $relative));
                }

                $created[] = $dir;
            }

            foreach ($plan as $item) {
                $source = (string) $item['source'];
                $target = $this->pathGuard->resolve($item['to']);
                if ($target !== $item['target'] || is_link($source)) {
                    throw ToolCallException::because(\sprintf('"%s" changed while it was being moved.', $item['from']));
                }

                // rename(2) replaces without a word
                if (!$item['caseOnly'] && (file_exists($target) || is_link($target))) {
                    throw ToolCallException::because(\sprintf('"%s" appeared while the batch ran.', $item['to']));
                }

                if (!@rename($source, $target)) {
                    throw ToolCallException::because(\sprintf('Could not move "%s".', $item['from']));
                }

                $done[] = $item;
            }
        } catch (ToolCallException|PathRefusedException $e) {
            $stuck = 0;
            foreach (array_reverse($done) as $item) {
                if (!@rename((string) $item['target'], (string) $item['source'])) {
                    ++$stuck;
                }
            }

            foreach (array_reverse($created) as $dir) {
                @rmdir($dir);
            }

            throw ToolCallException::because(\sprintf('%s %s', rtrim($e->getMessage(), '.').'.', 0 === $stuck ? 'Nothing was moved: the moves already done were put back.' : \sprintf('%d of %d moves already done could not be put back; check the folders.', $stuck, \count($done))));
        }

        $byDestination = [];
        foreach ($plan as $item) {
            $folder = \dirname($item['to']);
            $byDestination[$folder] = ($byDestination[$folder] ?? 0) + 1;
        }

        return ToolOutput::encode([
            'moved' => \count($plan),
            'created_dirs' => array_map(fn (string $dir): string => self::relative($dir, $this->pathGuard), $created),
            'by_destination' => $byDestination,
        ]);
    }

    private static function relative(string $path, PathGuard $pathGuard): string
    {
        $root = rtrim($pathGuard->root(), '/').'/';

        return str_starts_with($path, $root) ? substr($path, \strlen($root)) : $path;
    }
}

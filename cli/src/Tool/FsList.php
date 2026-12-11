<?php

declare(strict_types=1);

namespace Ada\Cli\Tool;

use Ada\Cli\Policy\PathGuard;
use Ada\Cli\Tool\Walk\WalkOptions;
use Ada\Cli\Tool\Walk\WorkspaceWalker;

/**
 * `fs_list` — read-only. Honours `.gitignore`, but the directory the caller names is always listed:
 * browsing a project should not spam hundreds of vendored files, yet asking "what's in vendor/" must work.
 * A big folder is read by pages (`offset`/`limit`, a character budget cuts a page early and says where to
 * resume), sorted and filtered, or summarised by type and year without listing it.
 */
final class FsList implements LocalToolInterface
{
    private const int DEFAULT_LIMIT = 200;
    private const int MAX_LIMIT = 500;
    private const int MAX_SCANNED = 20_000;

    /** the server cuts a result at 20 000 characters: a page stops before that, with a way to resume */
    private const int MAX_CHARS = 16_000;

    private readonly WorkspaceWalker $walker;

    public function __construct(private readonly PathGuard $pathGuard)
    {
        $this->walker = new WorkspaceWalker($pathGuard);
    }

    public function name(): string
    {
        return 'fs_list';
    }

    public function title(): string
    {
        return 'List files';
    }

    public function description(): string
    {
        return 'Lists files and directories under a path, relative to the workspace root. Honours .gitignore; set include_ignored to see everything. '
            .'Page with offset, sort, filter by extension, date or size, or pass summary.';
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
                'path' => ['type' => 'string', 'description' => 'Path relative to the workspace root.', 'default' => '.'],
                'depth' => ['type' => 'integer', 'description' => 'How many directory levels to descend (1-5).', 'default' => 1, 'minimum' => 1, 'maximum' => 5],
                'include_hidden' => ['type' => 'boolean', 'description' => 'Include dotfiles and dot-directories.', 'default' => false],
                'include_ignored' => ['type' => 'boolean', 'description' => 'Also list entries that .gitignore excludes.', 'default' => false],
                'offset' => ['type' => 'integer', 'description' => 'Entries to skip (next_offset).', 'default' => 0, 'minimum' => 0],
                'limit' => ['type' => 'integer', 'default' => self::DEFAULT_LIMIT, 'maximum' => self::MAX_LIMIT],
                'sort' => ['type' => 'string', 'enum' => ['name', 'mtime', 'size'], 'default' => 'name'],
                'descending' => ['type' => 'boolean', 'default' => false],
                'extensions' => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => 'Only files with these extensions, e.g. ["pdf"].'],
                'modified_after' => ['type' => 'string', 'description' => 'ISO date.'],
                'modified_before' => ['type' => 'string', 'description' => 'ISO date.'],
                'min_size' => ['type' => 'integer', 'description' => 'Bytes.'],
                'max_size' => ['type' => 'integer', 'description' => 'Bytes.'],
                'summary' => ['type' => 'boolean', 'description' => 'Counts by extension and year instead of entries.', 'default' => false],
            ],
        ];
    }

    public function call(array $arguments): string
    {
        $path = (string) ($arguments['path'] ?? '.');
        $depth = clamp((int) ($arguments['depth'] ?? 1), 1, 5);
        $includeHidden = (bool) ($arguments['include_hidden'] ?? false);
        $offset = max(0, (int) ($arguments['offset'] ?? 0));
        $limit = clamp((int) ($arguments['limit'] ?? self::DEFAULT_LIMIT), 1, self::MAX_LIMIT);
        $sort = (string) ($arguments['sort'] ?? 'name');
        if (!\in_array($sort, ['name', 'mtime', 'size'], true)) {
            throw ToolCallException::because('"sort" must be name, mtime or size.');
        }

        $extensions = null;
        if (isset($arguments['extensions'])) {
            $extensions = array_values(array_filter(array_map(static fn (mixed $e): string => ltrim(strtolower((string) $e), '.'), (array) $arguments['extensions']), static fn (string $e): bool => '' !== $e));
        }

        $after = self::date($arguments['modified_after'] ?? null, 'modified_after', false);
        $before = self::date($arguments['modified_before'] ?? null, 'modified_before', true);
        $minSize = isset($arguments['min_size']) ? (int) $arguments['min_size'] : null;
        $maxSize = isset($arguments['max_size']) ? (int) $arguments['max_size'] : null;
        $filtered = null !== $extensions || null !== $after || null !== $before || null !== $minSize || null !== $maxSize;

        $resolved = $this->pathGuard->resolve($path);
        if (!is_dir($resolved)) {
            throw ToolCallException::because(\sprintf('"%s" is not a directory.', $path));
        }

        $entries = [];
        $dirs = 0;
        $scanTruncated = false;
        $options = new WalkOptions(includeHidden: $includeHidden, includeIgnored: (bool) ($arguments['include_ignored'] ?? false), maxDepth: $depth);
        $ignoredSkipped = $this->walker->walk($resolved, $options, static function (string $absolute, string $display, bool $isDirectory) use (&$entries, &$dirs, &$scanTruncated, $filtered, $extensions, $after, $before, $minSize, $maxSize): bool {
            if (\count($entries) + $dirs >= self::MAX_SCANNED) {
                $scanTruncated = true;

                return false;
            }

            if ($isDirectory) {
                ++$dirs;
                if (!$filtered) {
                    $entries[] = ['name' => $display, 'type' => 'directory', 'size' => 0, 'mtime' => (int) (@filemtime($absolute) ?: 0)];
                }

                return true;
            }

            $size = (int) (@filesize($absolute) ?: 0);
            $mtime = (int) (@filemtime($absolute) ?: 0);
            if ((null !== $extensions && !\in_array(strtolower(pathinfo($display, \PATHINFO_EXTENSION)), $extensions, true))
                || (null !== $after && $mtime < $after) || (null !== $before && $mtime > $before)
                || (null !== $minSize && $size < $minSize) || (null !== $maxSize && $size > $maxSize)) {
                return true;
            }

            $entries[] = ['name' => $display, 'type' => 'file', 'size' => $size, 'mtime' => $mtime];

            return true;
        });

        if (true === ($arguments['summary'] ?? false)) {
            return ToolOutput::encode(['path' => $path] + self::summarize($entries, $dirs) + ['scan_truncated' => $scanTruncated, 'ignored_skipped' => $ignoredSkipped]);
        }

        // "name" is the walk order, already sorted: nothing changes for a call without the new parameters
        if ('name' !== $sort) {
            $keyed = array_map(static fn (array $e, int $i): array => [$e, $i], $entries, array_keys($entries));
            usort($keyed, static fn (array $a, array $b): int => ($a[0][$sort] <=> $b[0][$sort]) ?: $a[1] <=> $b[1]);
            $entries = array_column($keyed, 0);
        }

        if (true === ($arguments['descending'] ?? false)) {
            $entries = array_reverse($entries);
        }

        $total = \count($entries);
        $page = [];
        $chars = 0;
        foreach (\array_slice($entries, $offset, $limit) as $entry) {
            $row = ['name' => $entry['name'], 'type' => $entry['type'], 'size' => $entry['size'], 'mtime' => date(\DATE_ATOM, $entry['mtime'])];
            $chars += \strlen((string) json_encode($row, \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES)) + 1;
            if ($chars > self::MAX_CHARS && [] !== $page) {
                break;
            }

            $page[] = $row;
        }

        $next = $offset + \count($page);

        return ToolOutput::encode([
            'path' => $path,
            'entries' => $page,
            'total' => $total,
            'truncated' => $next < $total,
            'next_offset' => $next < $total ? $next : null,
            'scan_truncated' => $scanTruncated,
            'ignored_skipped' => $ignoredSkipped,
        ]);
    }

    /**
     * @param list<array{name: string, type: string, size: int, mtime: int}> $entries
     *
     * @return array<string, mixed>
     */
    private static function summarize(array $entries, int $dirs): array
    {
        $byExtension = [];
        $byYear = [];
        $files = array_values(array_filter($entries, static fn (array $e): bool => 'file' === $e['type']));
        foreach ($files as $file) {
            $ext = strtolower(pathinfo($file['name'], \PATHINFO_EXTENSION));
            $byExtension[$ext]['count'] = ($byExtension[$ext]['count'] ?? 0) + 1;
            $byExtension[$ext]['size'] = ($byExtension[$ext]['size'] ?? 0) + $file['size'];
            $year = date('Y', $file['mtime']);
            $byYear[$year] = ($byYear[$year] ?? 0) + 1;
        }

        uksort($byExtension, static fn (string|int $a, string|int $b): int => ($byExtension[$b]['count'] <=> $byExtension[$a]['count']) ?: strcmp((string) $a, (string) $b));
        ksort($byYear);
        $extensions = [];
        foreach (\array_slice($byExtension, 0, 30, true) as $ext => $stat) {
            $extensions[] = ['ext' => (string) $ext, 'count' => $stat['count'], 'size' => $stat['size']];
        }

        $bySize = $files;
        usort($bySize, static fn (array $a, array $b): int => $b['size'] <=> $a['size']);
        $byDate = $files;
        usort($byDate, static fn (array $a, array $b): int => $a['mtime'] <=> $b['mtime']);
        $dated = static fn (?array $f): ?array => null === $f ? null : ['name' => $f['name'], 'mtime' => date(\DATE_ATOM, $f['mtime'])];

        return [
            'total_files' => \count($files),
            'total_dirs' => $dirs,
            'total_size' => array_sum(array_column($files, 'size')),
            'by_extension' => $extensions,
            'by_year' => array_map(static fn (string|int $year, int $count): array => ['year' => (int) $year, 'count' => $count], array_keys($byYear), $byYear),
            'largest' => array_map(static fn (array $f): array => ['name' => $f['name'], 'size' => $f['size']], \array_slice($bySize, 0, 10)),
            'oldest' => $dated($byDate[0] ?? null),
            'newest' => $dated([] === $byDate ? null : $byDate[array_key_last($byDate)]),
        ];
    }

    private static function date(mixed $value, string $name, bool $endOfDay): ?int
    {
        if (null === $value || '' === $value) {
            return null;
        }

        try {
            // PHP reads "x" as a time zone: only an ISO date is accepted
            if (1 !== preg_match('/^\d{4}-\d{2}-\d{2}/', (string) $value)) {
                throw new \InvalidArgumentException();
            }

            $date = new \DateTimeImmutable((string) $value);
        } catch (\Exception) {
            throw ToolCallException::because(\sprintf('"%s" is not a valid ISO date (e.g. 2024-01-31).', $name));
        }

        // a bare date means the whole day
        if ($endOfDay && 1 === preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $value)) {
            $date = $date->setTime(23, 59, 59);
        }

        return $date->getTimestamp();
    }
}

<?php

declare(strict_types=1);

namespace Ada\Cli\Agent;

use Ada\Cli\Policy\PathGuard;
use Ada\Cli\Policy\PathRefusedException;
use Ada\Cli\Support\Clock;
use Ada\Cli\Tool\Walk\WalkOptions;
use Ada\Cli\Tool\Walk\WorkspaceWalker;

/**
 * The paths a `@` can complete to. Built by the same walk as the read-only tools — so `.gitignore`,
 * the deny list and symlinks are already out — on first use and at most every few seconds after.
 * Past the cap the list is incomplete, and a query naming a directory is searched there instead.
 */
final class FileIndex
{
    private const float REFRESH_SECONDS = 5.0;
    private const int SUB_WALK_DEPTH = 2;

    /** @var list<array{path: string, directory: bool}> */
    private array $entries = [];
    private ?float $builtAt = null;
    private bool $truncated = false;

    public function __construct(
        private readonly PathGuard $guard,
        private readonly Clock $clock,
        private readonly int $cap = 20_000,
    ) {
    }

    public function isTruncated(): bool
    {
        $this->refresh();

        return $this->truncated;
    }

    /**
     * @return list<array{path: string, directory: bool}>
     */
    public function search(string $query, int $limit = 20): array
    {
        $this->refresh();

        $entries = $this->entries;
        if ($this->truncated && str_contains($query, '/')) {
            $entries = $this->walkUnder($query) ?? $entries;
        }

        $needle = strtolower($query);
        $ranked = [];
        foreach ($entries as $entry) {
            $haystack = $entry['directory'] ? $entry['path'].'/' : $entry['path'];
            // nothing typed yet: only the top level
            $tier = '' === $needle ? (str_contains($entry['path'], '/') ? null : 0) : self::tier(strtolower($haystack), $needle);
            // a directory already typed in full has nothing left to complete
            if (null === $tier || strtolower($haystack) === $needle) {
                continue;
            }
            $ranked[] = [$tier, \strlen($haystack), $entry];
        }

        usort($ranked, static fn (array $a, array $b): int => [$a[0], $a[1], $a[2]['path']] <=> [$b[0], $b[1], $b[2]['path']]);

        return array_column(\array_slice($ranked, 0, $limit), 2);
    }

    private function refresh(): void
    {
        $now = $this->clock->now();
        if (null !== $this->builtAt && $now - $this->builtAt <= self::REFRESH_SECONDS) {
            return;
        }

        $this->builtAt = $now;
        $this->truncated = false;
        $this->entries = $this->collect($this->guard->base(), '', new WalkOptions(includeHidden: true), $this->cap, $this->truncated);
    }

    /**
     * @return list<array{path: string, directory: bool}>|null
     */
    private function walkUnder(string $query): ?array
    {
        $prefix = str_ends_with($query, '/') ? rtrim($query, '/') : \dirname($query);
        if ('.' === $prefix || '' === $prefix) {
            return null;
        }

        try {
            $directory = $this->guard->resolve($prefix);
        } catch (PathRefusedException) {
            return [];
        }
        if (!is_dir($directory)) {
            return [];
        }

        $truncated = false;

        return $this->collect($directory, $prefix, new WalkOptions(includeHidden: true, maxDepth: self::SUB_WALK_DEPTH), $this->cap, $truncated);
    }

    /**
     * @return list<array{path: string, directory: bool}>
     */
    private function collect(string $directory, string $prefix, WalkOptions $options, int $cap, bool &$truncated): array
    {
        $entries = [];
        (new WorkspaceWalker($this->guard))->walk($directory, $options, static function (string $absolute, string $relative, bool $isDirectory) use (&$entries, &$truncated, $prefix, $cap): bool {
            if (\count($entries) >= $cap) {
                $truncated = true;

                return false;
            }
            $entries[] = ['path' => '' === $prefix ? $relative : $prefix.'/'.$relative, 'directory' => $isDirectory];

            return true;
        });

        return $entries;
    }

    private static function tier(string $haystack, string $needle): ?int
    {
        if (str_starts_with($haystack, $needle)) {
            return 0;
        }

        $base = basename(rtrim($haystack, '/'));
        if (str_starts_with($base, $needle)) {
            return 1;
        }
        if (str_contains($base, $needle)) {
            return 2;
        }
        if (str_contains($haystack, $needle)) {
            return 3;
        }

        $at = 0;
        foreach (str_split($needle) as $char) {
            $found = strpos($haystack, $char, $at);
            if (false === $found) {
                return null;
            }
            $at = $found + 1;
        }

        return 4;
    }
}

<?php

declare(strict_types=1);

namespace Ada\Cli\Policy;

/**
 * Resolves and validates any path an MCP tool receives: reject a NUL byte,
 * join to the workspace root (an absolute path is judged as-is, never reinterpreted as
 * workspace-relative), lexically normalize `.`/`..` away, then resolve to a real path — walking
 * up to the closest existing ancestor for a path that does not exist yet (`fs_write`'s target) —
 * and require the result to sit strictly inside the root. Using realpath() on the existing
 * portion is what catches a symlink that escapes the root: it is resolved before the containment
 * check ever runs, so the check cannot be fooled by a link.
 */
final readonly class PathGuard
{
    public function __construct(
        private Workspace $workspace,
        private DenyList $denyList,
    ) {
    }

    public function denyList(): DenyList
    {
        return $this->denyList;
    }

    public function root(): string
    {
        return $this->workspace->root;
    }

    /** the working directory: where a relative path starts, and where the session context is read */
    public function base(): string
    {
        return $this->workspace->base;
    }

    /** whether the perimeter is the whole filesystem (`--read-only`), read but never written */
    public function readsWholeFilesystem(): bool
    {
        return $this->workspace->readOnly;
    }

    public function resolve(string $path): string
    {
        if (str_contains($path, "\0")) {
            throw PathRefusedException::forPath();
        }

        $segments = $this->normalize($this->joinToRoot($path));
        $resolved = $this->resolveClosestExisting($segments);

        $root = $this->workspace->root;
        if ('/' !== $root && $resolved !== $root && !str_starts_with($resolved, $root.'/')) {
            throw PathRefusedException::forPath();
        }

        if ($this->denyList->matches($resolved, $root)) {
            throw PathRefusedException::forPath();
        }

        return $resolved;
    }

    /**
     * resolve() for what ada reads by itself, unasked (instructions, their imports, skills): in a
     * read-only session, whose root is the whole disk, such a file is still the project's own.
     */
    public function resolveOwn(string $path): string
    {
        $resolved = $this->resolve($path);
        $base = $this->workspace->base;
        if ('/' === $this->workspace->root && '/' !== $base && $resolved !== $base && !str_starts_with($resolved, $base.'/')) {
            throw PathRefusedException::forPath();
        }

        return $resolved;
    }

    /**
     * Whether an already-resolved absolute path (typically discovered while walking a directory —
     * `fs_list`, `fs_search` — rather than requested directly) is on the deny list. `resolve()`
     * checks this too, but only for the single path a tool call names; a recursive walk visits many
     * paths that never pass through `resolve()` individually and must check each one itself before
     * reading, listing, or recursing into it.
     */
    public function isDenied(string $resolvedPath): bool
    {
        return $this->denyList->matches($resolvedPath, $this->workspace->root);
    }

    /**
     * The deny list's patterns, for a caller that wants to translate them into its own exclusion
     * syntax (e.g. `fs_search`'s `rg --glob '!<pattern>'`) as a scan-time optimization. isDenied()
     * remains the sole authority on what is actually withheld from a result.
     *
     * @return list<string>
     */
    public function denyPatterns(): array
    {
        return $this->denyList->patterns();
    }

    private function joinToRoot(string $path): string
    {
        $normalized = str_replace('\\', '/', $path);

        if (str_starts_with($normalized, '/') || 1 === preg_match('#^[A-Za-z]:#', $normalized)) {
            return $normalized;
        }

        return rtrim($this->workspace->base, '/').'/'.$normalized;
    }

    /**
     * @return list<string>
     */
    private function normalize(string $absolute): array
    {
        $segments = [];
        foreach (explode('/', $absolute) as $segment) {
            if ('' === $segment || '.' === $segment) {
                continue;
            }
            if ('..' === $segment) {
                array_pop($segments);
                continue;
            }
            $segments[] = $segment;
        }

        return $segments;
    }

    /**
     * @param list<string> $segments
     */
    private function resolveClosestExisting(array $segments): string
    {
        $isDriveLetter = [] !== $segments && 1 === preg_match('#^[A-Za-z]:$#', $segments[0]);

        for ($count = \count($segments); $count >= 0; --$count) {
            $candidate = $this->reconstruct(\array_slice($segments, 0, $count), $isDriveLetter);
            $real = realpath($candidate);

            if (false === $real) {
                continue;
            }

            $tail = \array_slice($segments, $count);
            $real = str_replace('\\', '/', $real);

            return [] === $tail ? $real : rtrim($real, '/').'/'.implode('/', $tail);
        }

        throw PathRefusedException::forPath();
    }

    /**
     * @param list<string> $segments
     */
    private function reconstruct(array $segments, bool $isDriveLetter): string
    {
        if ([] === $segments) {
            return $isDriveLetter ? '.' : '/';
        }

        return $isDriveLetter ? implode('/', $segments) : '/'.implode('/', $segments);
    }
}

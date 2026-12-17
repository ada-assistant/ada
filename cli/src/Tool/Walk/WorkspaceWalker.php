<?php

declare(strict_types=1);

namespace Ada\Cli\Tool\Walk;

use Ada\Cli\Policy\PathGuard;

/**
 * The one directory walk behind the read-only tools: sorted, depth-first, never through a symlink or a
 * deny-listed path, and — unless asked — not into what `.gitignore` excludes. `.git` is never entered.
 */
final class WorkspaceWalker
{
    /** over the whole filesystem a rare pattern would otherwise scan the disk for minutes */
    private const int MAX_VISITED_WHOLE_FILESYSTEM = 100_000;

    private int $visited = 0;
    private bool $limited = false;

    public function __construct(
        private readonly PathGuard $pathGuard,
        private readonly int $maxVisitedWholeFilesystem = self::MAX_VISITED_WHOLE_FILESYSTEM,
    ) {
    }

    /** whether the last walk stopped at the scan limit rather than at the end of the tree */
    public function limitReached(): bool
    {
        return $this->limited;
    }

    /**
     * Calls `$visit(absolute, relative-to-$directory, isDirectory, level)` for every entry; returning
     * `false` stops the walk. Returns how many entries `.gitignore` kept out. The directory itself is
     * walked even when it is ignored: it was named on purpose.
     *
     * @param \Closure(string, string, bool, int): bool $visit
     */
    public function walk(string $directory, WalkOptions $options, \Closure $visit): int
    {
        $this->visited = 0;
        $this->limited = false;
        $root = $this->pathGuard->root();
        $relative = str_starts_with($directory, $root) ? trim(substr($directory, \strlen($root)), '/') : '';
        $skipped = 0;

        $this->descend($directory, '', $relative, 1, IgnoreRules::forDirectory($root, $directory), $options, $visit, $skipped);

        return $skipped;
    }

    /**
     * @param \Closure(string, string, bool, int): bool $visit
     */
    private function descend(string $directory, string $display, string $fromRoot, int $level, IgnoreRules $rules, WalkOptions $options, \Closure $visit, int &$skipped): bool
    {
        // a directory the system keeps closed (macOS privacy folders, a locked one) is skipped; a warning would land on the terminal UI
        $names = @scandir($directory);
        if (false === $names) {
            return true;
        }
        sort($names);

        foreach ($names as $name) {
            if ('.' === $name || '..' === $name || '.git' === $name) {
                continue;
            }
            if (!$options->includeHidden && str_starts_with($name, '.')) {
                continue;
            }

            $absolute = $directory.'/'.$name;
            // a symlink is never followed: one planted in the workspace could walk a tool out of the
            // root, and PathGuard only vets the single path a call names, not what a walk discovers
            if (is_link($absolute) || $this->pathGuard->isDenied($absolute)) {
                continue;
            }

            if ($this->pathGuard->readsWholeFilesystem() && ++$this->visited > $this->maxVisitedWholeFilesystem) {
                $this->limited = true;

                return false;
            }

            $isDirectory = is_dir($absolute);
            $entryFromRoot = '' === $fromRoot ? $name : $fromRoot.'/'.$name;
            if (!$options->includeIgnored && $rules->ignores($entryFromRoot, $isDirectory)) {
                ++$skipped;

                continue;
            }

            $entryDisplay = '' === $display ? $name : $display.'/'.$name;
            if (!$visit($absolute, $entryDisplay, $isDirectory, $level)) {
                return false;
            }

            if ($isDirectory && (null === $options->maxDepth || $level < $options->maxDepth)
                && !$this->descend($absolute, $entryDisplay, $entryFromRoot, $level + 1, $rules->descend($absolute, $entryFromRoot), $options, $visit, $skipped)) {
                return false;
            }
        }

        return true;
    }
}

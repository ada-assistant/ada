<?php

declare(strict_types=1);

namespace Ada\Cli\Support;

use Ada\Cli\Policy\PathGuard;

/**
 * What `/diff` shows: the working-tree (or staged) changes of the files the deny list lets through,
 * as a stat block then a unified diff, cut to {@see MAX_LINES}. Untracked files are not part of
 * `git diff`; the caller says so.
 */
final class GitDiff
{
    public const int MAX_LINES = 400;
    private const int MAX_FILES = 300;

    /**
     * @param \Closure(list<string>): ?string $run  runs a git command (see {@see Git::runner()})
     * @param list<string>|null               $only restrict to these paths (as the model named them), null for everything
     *
     * @return ?string Markdown; '' when nothing changed, null when git could not answer (not a repository, no git)
     */
    public static function render(PathGuard $pathGuard, \Closure $run, bool $staged, ?array $only = null): ?string
    {
        $cached = $staged ? ['--cached'] : [];
        $names = $run([...Git::PREFIX, ...Git::DIFF, ...$cached, '--name-only', '-z']);
        if (null === $names) {
            return null;
        }

        $wanted = null === $only ? null : array_flip(array_map(static fn (string $path): string => self::relative($pathGuard, $path), $only));
        $paths = [];
        foreach (explode("\0", $names) as $path) {
            if ('' === $path || $pathGuard->isDenied($pathGuard->base().'/'.$path) || (null !== $wanted && !isset($wanted[$path]))) {
                continue;
            }
            $paths[] = $path;
        }

        if ([] === $paths) {
            return '';
        }

        $omitted = max(0, \count($paths) - self::MAX_FILES);
        $paths = \array_slice($paths, 0, self::MAX_FILES);
        $command = static fn (string ...$options): array => [...Git::PREFIX, '--literal-pathspecs', ...Git::DIFF, ...$cached, ...$options, '--', ...$paths];

        $stat = $run($command('--stat'));
        $diff = $run($command());
        if (null === $stat || null === $diff) {
            return null;
        }

        $lines = explode("\n", rtrim($diff, "\n"));
        $cut = \count($lines) > self::MAX_LINES;
        if ($cut) {
            $lines = \array_slice($lines, 0, self::MAX_LINES);
        }

        $markdown = self::fenced(rtrim($stat, "\n"), '')."\n\n".self::fenced(implode("\n", $lines), 'diff');
        if ($cut) {
            $markdown .= \sprintf("\n\n_Cut after %d lines: run `git diff` for the rest._", self::MAX_LINES);
        }
        if ($omitted > 0) {
            $markdown .= \sprintf("\n\n_%d more files are not shown._", $omitted);
        }

        return $markdown;
    }

    /** a path as git prints it: relative to the root, no leading `./` */
    private static function relative(PathGuard $pathGuard, string $path): string
    {
        $root = $pathGuard->base().'/';
        if (str_starts_with($path, $root)) {
            $path = substr($path, \strlen($root));
        }

        return str_starts_with($path, './') ? substr($path, 2) : $path;
    }

    /** the fence is longer than any backtick run inside, so a diff of a Markdown file cannot close it early */
    private static function fenced(string $text, string $language): string
    {
        preg_match_all('/`+/', $text, $runs);
        $length = max(3, 1 + max(array_map('strlen', $runs[0]) ?: [0]));
        $fence = str_repeat('`', $length);

        return $fence.$language."\n".$text."\n".$fence;
    }
}

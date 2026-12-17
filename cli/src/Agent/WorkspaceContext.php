<?php

declare(strict_types=1);

namespace Ada\Cli\Agent;

use Ada\Cli\Policy\PathGuard;
use Ada\Cli\Policy\PathRefusedException;
use Ada\Cli\Support\Clock;
use Ada\Cli\Support\SystemClock;
use Ada\Cli\Support\XdgPaths;
use Ada\Cli\Tool\Walk\WalkOptions;
use Ada\Cli\Tool\Walk\WorkspaceWalker;

/**
 * The instructions the conversation starts from, read once: the user's own (`~/.config/ada/AGENTS.md`),
 * the project's `AGENTS.md` / `CLAUDE.md` at the root, and the list of those nested deeper (their content
 * is read on demand). The project's go through PathGuard like any tool, so a symlink out of the root or a
 * denied file is never read; the personal file is the user's own, read from its one fixed path.
 */
final class WorkspaceContext
{
    public const int MAX_LENGTH = 24_000;
    public const int MAX_PERSONAL_LENGTH = 4_000;

    private const array FILES = ['AGENTS.md', 'CLAUDE.md'];
    private const int MAX_NESTED = 20;
    private const int MAX_NESTED_DEPTH = 4;
    private const int MAX_SCANNED_ENTRIES = 20_000;

    // read before the first message leaves, with the terminal waiting: a slow disk must not hold it
    private const float NESTED_SCAN_SECONDS = 0.3;
    private const string PERSONAL_HEADING = '## ~/.config/ada/AGENTS.md';

    public static function personalInstructionsPath(): string
    {
        return XdgPaths::configDir().'/AGENTS.md';
    }

    public static function read(PathGuard $pathGuard, ?string $personalPath = null, ?Clock $clock = null): WorkspaceNotes
    {
        $personal = null === $personalPath ? null : self::readPersonal($personalPath, self::MAX_PERSONAL_LENGTH);

        return new WorkspaceNotes(
            self::section($personal),
            self::readProject($pathGuard),
            self::nested($pathGuard, $clock ?? new SystemClock()),
        );
    }

    private static function section(?string $personal): ?string
    {
        return null === $personal ? null : self::PERSONAL_HEADING."\n\n".$personal;
    }

    private static function readPersonal(string $path, int $limit): ?string
    {
        if (!is_file($path)) {
            return null;
        }

        $content = trim((string) @file_get_contents($path, length: $limit * 4 + 1));

        return '' === $content ? null : self::truncate($content, $limit);
    }

    private static function readProject(PathGuard $pathGuard): ?string
    {
        $sections = [];
        $length = 0;

        foreach (self::FILES as $name) {
            try {
                $path = $pathGuard->resolve($name);
            } catch (PathRefusedException) {
                continue;
            }

            if (!is_file($path)) {
                continue;
            }

            $content = trim((string) file_get_contents($path, length: self::MAX_LENGTH * 4 + 1));
            if ('' === $content) {
                continue;
            }

            $room = self::MAX_LENGTH - $length;
            if ($room <= 0) {
                break;
            }

            $content = self::truncate($content, $room);
            $sections[] = "## {$name}\n\n{$content}";
            $length += mb_strlen($content);
        }

        return [] === $sections ? null : implode("\n\n", $sections);
    }

    private static function nested(PathGuard $pathGuard, Clock $clock): ?string
    {
        $found = [];
        $scanned = 0;
        $deadline = $clock->now() + self::NESTED_SCAN_SECONDS;

        (new WorkspaceWalker($pathGuard))->walk($pathGuard->base(), new WalkOptions(maxDepth: self::MAX_NESTED_DEPTH), static function (string $absolute, string $relative, bool $isDirectory, int $level) use (&$found, &$scanned, $clock, $deadline): bool {
            if (!$isDirectory && $level > 1 && \in_array(basename($relative), self::FILES, true)) {
                $found[] = $relative;
            }

            return \count($found) < self::MAX_NESTED && ++$scanned < self::MAX_SCANNED_ENTRIES && $clock->now() <= $deadline;
        });

        if ([] === $found) {
            return null;
        }

        return "## Nested instructions\n\nMore instructions apply inside some directories; read them with fs_read before working there:\n"
            .implode("\n", array_map(static fn (string $path): string => '- '.$path, $found));
    }

    private static function truncate(string $content, int $limit): string
    {
        return mb_strlen($content) > $limit
            ? mb_substr($content, 0, $limit)."\n\n[truncated: the file is longer than the context limit]"
            : $content;
    }
}

<?php

declare(strict_types=1);

namespace Ada\Cli\Agent;

use Ada\Cli\Policy\PathGuard;
use Ada\Cli\Policy\PathRefusedException;

/**
 * `@path` in a message: which of them name something the workspace really holds. A mention reads
 * nothing; it only lets the model skip its search, and `fs_read` still does the reading.
 */
final class FileMentions
{
    private const int MAX_MENTIONS = 20;

    // a mention starts the line or follows a blank or an opening bracket, so `me@example.com` is not one
    private const string START = '(?<![^\s(\[{"\'])@';
    private const string TRAILING_PUNCTUATION = '.,;:!?)]}\'"';

    /**
     * @return list<string> the paths as typed (unescaped), existing and allowed by the guard
     */
    public static function resolve(string $message, PathGuard $guard): array
    {
        if (1 > preg_match_all('/'.self::START.'((?:\\\\ |[^\s])+)/', $message, $matches)) {
            return [];
        }

        $paths = [];
        foreach ($matches[1] as $raw) {
            $path = self::accepted(str_replace('\ ', ' ', $raw), $guard);
            if (null !== $path && !\in_array($path, $paths, true)) {
                $paths[] = $path;
            }
            if (self::MAX_MENTIONS === \count($paths)) {
                break;
            }
        }

        return $paths;
    }

    /**
     * @param list<string> $paths
     */
    public static function note(array $paths): ?string
    {
        return [] === $paths ? null : 'Files mentioned: '.implode(', ', $paths);
    }

    public static function escape(string $path): string
    {
        return str_replace(' ', '\ ', $path);
    }

    /**
     * What the user is typing after the last `@`, when the line ends on a mention in progress.
     */
    public static function lastToken(string $line): ?string
    {
        if (1 !== preg_match('/'.self::START.'((?:\\\\ |[^\s])*)$/', $line, $match)) {
            return null;
        }

        return str_replace('\ ', ' ', $match[1]);
    }

    /**
     * The token replaced by a mention of $path, for the line being completed.
     */
    public static function replaceLastToken(string $line, string $path, bool $directory): string
    {
        $head = (string) preg_replace('/'.self::START.'(?:\\\\ |[^\s])*$/', '', $line);

        return $head.'@'.self::escape($path).($directory ? '/' : ' ');
    }

    private static function accepted(string $path, PathGuard $guard): ?string
    {
        if (self::exists($path, $guard)) {
            return $path;
        }

        // "look at @src/Foo.php." — the full stop ends the sentence, not the name
        $trimmed = rtrim($path, self::TRAILING_PUNCTUATION);

        return '' !== $trimmed && $trimmed !== $path && self::exists($trimmed, $guard) ? $trimmed : null;
    }

    private static function exists(string $path, PathGuard $guard): bool
    {
        try {
            return file_exists($guard->resolve($path));
        } catch (PathRefusedException) {
            return false;
        }
    }
}

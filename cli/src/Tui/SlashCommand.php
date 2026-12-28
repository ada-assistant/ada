<?php

declare(strict_types=1);

namespace Ada\Cli\Tui;

/**
 * Splits a submitted line into a command name and its argument — `/model`, `/login server`,
 * `/logout` — or null when the line is a plain message, not a command.
 */
final class SlashCommand
{
    /**
     * @return array{name: string, argument: string}|null
     */
    public static function parse(string $input): ?array
    {
        // a lone slash is a command still being typed, never a message
        if ('/' === $input) {
            return ['name' => '', 'argument' => ''];
        }

        // a name, then nothing or a blank: `/etc/hosts is wrong` is a message that starts with a path
        if (1 !== preg_match('#^/([A-Za-z0-9][A-Za-z0-9_-]*)(?:\s+(.*))?$#s', $input, $match)) {
            return null;
        }

        return ['name' => $match[1], 'argument' => trim($match[2] ?? '')];
    }

    /**
     * The command-name prefix to filter completion suggestions on — null once the line has moved
     * past the command name (a space was typed) or isn't a command at all.
     */
    public static function completionPrefix(string $input): ?string
    {
        if (!str_starts_with($input, '/')) {
            return null;
        }

        $rest = substr($input, 1);

        return str_contains($rest, ' ') ? null : $rest;
    }
}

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
        if (!str_starts_with($input, '/')) {
            return null;
        }

        $rest = substr($input, 1);
        $spacePos = strpos($rest, ' ');

        if (false === $spacePos) {
            return ['name' => $rest, 'argument' => ''];
        }

        return ['name' => substr($rest, 0, $spacePos), 'argument' => trim(substr($rest, $spacePos + 1))];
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

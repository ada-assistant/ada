<?php

declare(strict_types=1);

namespace Ada\Cli\Hook;

/**
 * One `hooks.json`, read strictly: a file that is not exactly what is expected gives no hook at all
 * and says why, never the part of it that happened to parse.
 */
final readonly class HookFile
{
    public const int MAX_BYTES = 65_536;
    public const int MAX_HOOKS_PER_EVENT = 20;
    public const int MAX_COMMAND_LENGTH = 2_000;

    /**
     * @param list<Hook> $hooks
     */
    private function __construct(public array $hooks, public ?string $error, public ?string $hash)
    {
    }

    /**
     * @param Hook::PERSONAL|Hook::PROJECT $source
     */
    public static function read(string $path, string $source): ?self
    {
        if (!is_file($path)) {
            return null;
        }

        if (is_link($path) || filesize($path) > self::MAX_BYTES) {
            return new self([], 'it is a symlink or is too large', null);
        }

        $raw = @file_get_contents($path);
        if (false === $raw) {
            return new self([], 'it cannot be read', null);
        }

        $hash = hash('sha256', $raw);
        $decoded = json_decode($raw, true);
        if (!\is_array($decoded) || array_is_list($decoded)) {
            return new self([], 'it is not a JSON object', $hash);
        }

        $hooks = [];
        foreach ($decoded as $name => $entries) {
            $event = HookEvent::tryFrom((string) $name);
            if (null === $event) {
                return new self([], \sprintf('"%s" is not an event (before_tool, after_tool, turn_end)', $name), $hash);
            }

            if (!\is_array($entries) || !array_is_list($entries) || \count($entries) > self::MAX_HOOKS_PER_EVENT) {
                return new self([], \sprintf('"%s" must be a list of at most %d hooks', $name, self::MAX_HOOKS_PER_EVENT), $hash);
            }

            foreach ($entries as $i => $entry) {
                $run = \is_array($entry) ? ($entry['run'] ?? null) : null;
                $tools = \is_array($entry) ? ($entry['tools'] ?? []) : null;
                if (!\is_string($run) || '' === trim($run) || \strlen($run) > self::MAX_COMMAND_LENGTH || str_contains($run, "\0")
                    || !\is_array($tools) || !array_is_list($tools) || $tools !== array_filter($tools, \is_string(...))
                    || [] !== array_diff(array_keys($entry), ['run', 'tools'])) {
                    return new self([], \sprintf('%s[%d] must be {"run": "<command>", "tools": ["<tool>", …]} and nothing else', $name, $i), $hash);
                }

                $hooks[] = new Hook($event, $run, $tools, $source);
            }
        }

        return new self($hooks, null, $hash);
    }
}

<?php

declare(strict_types=1);

namespace Ada\Cli\Policy;

use Ada\Cli\Support\XdgPaths;

/**
 * `~/.config/ada/policy.json` — the one user-editable extension point for the local guard-rails
 * Never disable a default; only add to it. A missing file is "no extra
 * rules". A file that exists but cannot be read as JSON is an error, not a shrug: a typo in an
 * `allow_commands` list would otherwise turn a strict allow-list into "anything goes" unnoticed.
 */
final readonly class PolicyConfig
{
    /**
     * @param list<string> $denyPaths
     * @param list<string> $denyCommands
     * @param list<string> $allowCommands
     */
    private function __construct(
        public array $denyPaths,
        public array $denyCommands,
        public array $allowCommands,
    ) {
    }

    public static function load(?string $pathOverride = null): self
    {
        $path = $pathOverride ?? XdgPaths::configDir().'/policy.json';
        if (!is_file($path)) {
            return new self([], [], []);
        }

        $raw = @file_get_contents($path);
        $decoded = \is_string($raw) ? json_decode($raw, true) : null;
        if (!\is_array($decoded)) {
            throw new PolicyException(\sprintf('%s exists but is not a valid JSON object: fix or delete it — ada will not guess which of your rules were meant.', $path));
        }

        return new self(
            self::stringList($decoded['deny'] ?? null),
            self::stringList($decoded['deny_commands'] ?? null),
            self::stringList($decoded['allow_commands'] ?? null),
        );
    }

    /**
     * @return list<string>
     */
    private static function stringList(mixed $value): array
    {
        if (!\is_array($value)) {
            return [];
        }

        return array_values(array_filter($value, \is_string(...)));
    }
}

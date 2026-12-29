<?php

declare(strict_types=1);

namespace Ada\Cli\McpServer;

/**
 * One `mcp.json`, read strictly: a file that is not exactly what is expected gives no server at all
 * and says why. `mcpServers` is read like `servers`, for a file written for another agent.
 */
final readonly class ServerFile
{
    public const int MAX_BYTES = 65_536;
    public const int MAX_SERVERS = 10;
    private const int MAX_ARGUMENTS = 40;
    private const int MAX_VALUE_LENGTH = 2_000;

    /**
     * @param list<ServerConfig> $servers
     */
    private function __construct(public array $servers, public ?string $error, public ?string $hash)
    {
    }

    /**
     * @param ServerConfig::PERSONAL|ServerConfig::PROJECT $source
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
        $entries = \is_array($decoded) ? ($decoded['servers'] ?? $decoded['mcpServers'] ?? null) : null;
        if (!\is_array($entries) || ([] !== $entries && array_is_list($entries)) || \count($entries) > self::MAX_SERVERS) {
            return new self([], \sprintf('it must be {"servers": {"<name>": {…}}} with at most %d servers', self::MAX_SERVERS), $hash);
        }

        $servers = [];
        foreach ($entries as $name => $entry) {
            $name = (string) $name;
            if (1 !== preg_match('/^[a-z0-9][a-z0-9-]{0,11}$/', $name)) {
                return new self([], \sprintf('"%s" is not a server name (lower-case letters, digits and hyphens, 12 at most)', mb_substr($name, 0, 40)), $hash);
            }

            $error = self::check($entry);
            if (null !== $error) {
                return new self([], \sprintf('server "%s": %s', $name, $error), $hash);
            }

            $servers[] = new ServerConfig($name, $entry['command'], array_values($entry['args'] ?? []), $entry['env'] ?? [], true === ($entry['network'] ?? false), $source);
        }

        return new self($servers, null, $hash);
    }

    private static function check(mixed $entry): ?string
    {
        if (!\is_array($entry)) {
            return 'must be an object';
        }

        if ([] !== ($unknown = array_diff(array_keys($entry), ['command', 'args', 'env', 'network', 'type']))) {
            return \sprintf('"%s" is not understood (command, args, env, network)', implode('", "', array_map(strval(...), $unknown)));
        }

        if ('stdio' !== ($entry['type'] ?? 'stdio')) {
            return 'only a server started as a program ("command") is supported, not one reached at an address';
        }

        $text = static fn (mixed $value): bool => \is_string($value) && '' !== $value && \strlen($value) <= self::MAX_VALUE_LENGTH && !str_contains($value, "\0");
        if (!$text($entry['command'] ?? null)) {
            return '"command" must be the program to start';
        }

        $arguments = $entry['args'] ?? [];
        if (!\is_array($arguments) || !array_is_list($arguments) || \count($arguments) > self::MAX_ARGUMENTS || $arguments !== array_filter($arguments, static fn (mixed $value): bool => \is_string($value) && \strlen($value) <= self::MAX_VALUE_LENGTH && !str_contains($value, "\0"))) {
            return '"args" must be a list of strings';
        }

        $environment = $entry['env'] ?? [];
        if (!\is_array($environment) || ([] !== $environment && array_is_list($environment))) {
            return '"env" must be an object of strings';
        }
        foreach ($environment as $key => $value) {
            if (1 !== preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', (string) $key) || !\is_string($value) || \strlen($value) > self::MAX_VALUE_LENGTH || str_contains($value, "\0")) {
                return '"env" must be an object of strings';
            }
        }

        return isset($entry['network']) && !\is_bool($entry['network']) ? '"network" must be true or false' : null;
    }
}

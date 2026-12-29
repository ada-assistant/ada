<?php

declare(strict_types=1);

namespace Ada\Cli\McpServer;

/**
 * One server of an `mcp.json`: a program ada starts and talks to over its standard input and output.
 */
final readonly class ServerConfig
{
    public const string PERSONAL = 'personal';
    public const string PROJECT = 'project';

    /**
     * @param list<string>                 $arguments
     * @param array<string, string>        $environment given to the server as written: no variable of the user's is expanded into it
     * @param self::PERSONAL|self::PROJECT $source
     */
    public function __construct(
        public string $name,
        public string $command,
        public array $arguments,
        public array $environment,
        public bool $network,
        public string $source,
    ) {
    }

    public function commandLine(): string
    {
        return implode(' ', array_map(escapeshellarg(...), [$this->command, ...$this->arguments]));
    }

    public function describe(): string
    {
        // what it is started with changes what runs (`NODE_OPTIONS`, `PATH`): shown with the command it is approved with
        $environment = implode(' ', array_map(static fn (string $name, string $value): string => $name.'='.(mb_strlen($value) > 80 ? mb_substr($value, 0, 80).'…' : $value), array_keys($this->environment), $this->environment));

        return trim($environment.' '.$this->command.' '.implode(' ', $this->arguments)).($this->network ? ' (with network)' : '');
    }
}

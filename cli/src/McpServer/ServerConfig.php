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
        return trim($this->command.' '.implode(' ', $this->arguments)).($this->network ? ' (with network)' : '');
    }
}

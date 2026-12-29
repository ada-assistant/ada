<?php

declare(strict_types=1);

namespace Ada\Cli\McpServer;

use Ada\Cli\Tool\LocalToolInterface;
use Ada\Cli\Tool\ToolCallException;

/**
 * One tool of a local MCP server, announced to the assistant under `x_<server>_<tool>`. Never
 * read-only, whatever the server says of it: every call is approved by the user, like a command.
 */
final readonly class ServerTool implements LocalToolInterface
{
    public const string PREFIX = 'x_';

    /**
     * @param array<string, mixed> $schema
     */
    public function __construct(
        private Servers $servers,
        public string $server,
        public string $remoteName,
        private string $localName,
        private string $description,
        private array $schema,
    ) {
    }

    public static function isOne(string $toolName): bool
    {
        return str_starts_with($toolName, self::PREFIX);
    }

    public function name(): string
    {
        return $this->localName;
    }

    public function title(): string
    {
        return $this->server.': '.$this->remoteName;
    }

    public function description(): string
    {
        return $this->description;
    }

    public function readOnly(): bool
    {
        return false;
    }

    public function inputSchema(): array
    {
        return $this->schema;
    }

    public function call(array $arguments): string
    {
        try {
            return $this->servers->call($this->server, $this->remoteName, $arguments);
        } catch (McpException $e) {
            throw ToolCallException::because(\sprintf('The "%s" server failed: %s', $this->server, $e->getMessage()));
        }
    }
}

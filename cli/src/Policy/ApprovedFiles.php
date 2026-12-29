<?php

declare(strict_types=1);

namespace Ada\Cli\Policy;

use Ada\Cli\Support\XdgPaths;

/**
 * Which file of a project the user approved (its hooks, its MCP servers: one store each), by
 * workspace and by the exact bytes approved: a file that changed since (a pull, an edit by the model)
 * is no longer approved.
 */
final class ApprovedFiles
{
    public function __construct(private readonly ?string $path)
    {
    }

    public static function forHooks(): self
    {
        return new self(XdgPaths::stateDir().'/hooks.json');
    }

    public static function forMcpServers(): self
    {
        return new self(XdgPaths::stateDir().'/mcp.json');
    }

    public function isApproved(string $workspaceRoot, string $hash): bool
    {
        return hash_equals((string) ($this->read()[$workspaceRoot] ?? ''), $hash);
    }

    public function approve(string $workspaceRoot, string $hash): void
    {
        $this->write([$workspaceRoot => $hash] + $this->read());
    }

    public function revoke(string $workspaceRoot): void
    {
        $approved = $this->read();
        unset($approved[$workspaceRoot]);
        $this->write($approved);
    }

    /**
     * @return array<string, string>
     */
    private function read(): array
    {
        if (null === $this->path || !is_file($this->path)) {
            return [];
        }

        $decoded = json_decode((string) @file_get_contents($this->path), true);

        return \is_array($decoded) ? array_filter($decoded, \is_string(...)) : [];
    }

    /**
     * @param array<string, string> $approved
     */
    private function write(array $approved): void
    {
        if (null === $this->path) {
            return;
        }

        $directory = \dirname($this->path);
        if (!is_dir($directory)) {
            @mkdir($directory, 0o700, true);
        }

        $temporary = $this->path.'.'.bin2hex(random_bytes(4));
        if (false !== @file_put_contents($temporary, json_encode($approved, \JSON_PRETTY_PRINT | \JSON_UNESCAPED_SLASHES)."\n")) {
            @chmod($temporary, 0o600);
            @rename($temporary, $this->path);
        }
    }
}

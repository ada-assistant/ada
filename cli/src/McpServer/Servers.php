<?php

declare(strict_types=1);

namespace Ada\Cli\McpServer;

use Ada\Cli\Mcp\CallDeadline;
use Ada\Cli\Policy\ApprovedFiles;
use Ada\Cli\Policy\PathGuard;
use Ada\Cli\Policy\PathRefusedException;
use Ada\Cli\Support\XdgPaths;
use Ada\Cli\Tool\Shell\Interruption;
use Ada\Cli\Tool\ToolCallException;

/**
 * The MCP servers of this machine: the user's (`~/.config/ada/mcp.json`) and the project's
 * (`.agents/mcp.json`, once approved, for its exact bytes). They are started once, before the tools
 * are announced: the tool block of a conversation never moves afterwards, so a server that was not
 * ready in time gives its tools to the next launch, not to this one.
 *
 * What a server offers is untrusted: a name is rewritten into what the wire accepts, a description
 * is cut, and no call runs without the user's approval, whatever the server says of its own tools.
 */
final class Servers
{
    public const string PROJECT_FILE = '.agents/mcp.json';
    public const int MAX_TOOLS = 40;

    // device_<slug>_<name> must fit the 64 characters every backend gives a function name
    public const int MAX_NAME_LENGTH = 36;
    public const float START_SECONDS = 10.0;
    public const float CALL_SECONDS = 120.0;
    private const int MAX_DESCRIPTION_LENGTH = 1_000;
    private const int MAX_SCHEMA_BYTES = 12_000;
    private const int MAX_RESULT_CHARS = 16_000;

    /** @var array<string, array{config: ServerConfig, client: ?StdioClient, error: ?string, tools: int, skipped: int}> */
    private array $servers = [];

    /** @var list<ServerTool> */
    private array $tools = [];
    private bool $started = false;

    /**
     * @param (\Closure(ServerConfig): StdioClient)|null $launch null where no server can be started (no OS sandbox)
     */
    public function __construct(
        private readonly PathGuard $pathGuard,
        private readonly ApprovedFiles $approvals,
        private readonly ?string $personalPath,
        private readonly ?\Closure $launch,
        // consulted while a call waits: the session keeps its heartbeat through it, and Esc gives the call up
        private readonly ?Interruption $interruption = null,
        private readonly ?CallDeadline $deadline = null,
    ) {
    }

    public function __destruct()
    {
        $this->stopAll();
    }

    public static function personalPath(): string
    {
        return XdgPaths::configDir().'/mcp.json';
    }

    /**
     * Starts every configured server and asks each for its tools, all at once, within START_SECONDS.
     */
    public function start(): void
    {
        if ($this->started || null === $this->launch) {
            return;
        }
        $this->started = true;

        foreach ($this->configured() as $config) {
            if (isset($this->servers[$config->name])) {
                continue; // the user's own server keeps its name
            }
            $this->servers[$config->name] = ['config' => $config, 'client' => null, 'error' => null, 'tools' => 0, 'skipped' => 0];
        }

        $this->handshake(array_keys($this->servers));
    }

    /**
     * @return list<ServerTool>
     */
    public function tools(): array
    {
        return $this->tools;
    }

    /**
     * @param array<string, mixed> $arguments
     */
    public function call(string $server, string $tool, array $arguments): string
    {
        $client = $this->servers[$server]['client'] ?? null;
        if (null === $client || !$client->isRunning()) {
            throw new McpException('it is not running. The user can start it again with /mcp restart '.$server.'.');
        }

        $this->interruption?->consume();
        // never longer than the server waits for this call: it would run to its end for a worker that gave up on it
        $result = $client->request('tools/call', ['name' => $tool, 'arguments' => (object) $arguments], $this->deadline?->within(self::CALL_SECONDS) ?? self::CALL_SECONDS, fn (): bool => true === $this->interruption?->poll());
        $text = self::render($result);
        if (true === ($result['isError'] ?? false)) {
            throw ToolCallException::because('' === $text ? 'The tool reported an error without saying more.' : $text);
        }

        return $text;
    }

    /**
     * @return ?string why it could not be started again
     */
    public function restart(string $name): ?string
    {
        if (!isset($this->servers[$name])) {
            return 'No server of that name is loaded.';
        }

        $this->servers[$name]['client']?->stop();
        $this->servers[$name]['client'] = null;
        $this->servers[$name]['error'] = null;
        $this->handshake([$name], announce: false);

        return $this->servers[$name]['error'];
    }

    public function stopAll(): void
    {
        foreach ($this->servers as $name => $server) {
            $server['client']?->stop();
            $this->servers[$name]['client'] = null;
        }
    }

    /**
     * @return array{available: bool, servers: list<array{name: string, source: string, command: string, running: bool, error: ?string, tools: int, skipped: int}>, personal: array{path: ?string, error: ?string}, project: array{exists: bool, approved: bool, hash: ?string, error: ?string, servers: list<ServerConfig>}}
     */
    public function status(): array
    {
        $personal = null === $this->personalPath ? null : ServerFile::read($this->personalPath, ServerConfig::PERSONAL);
        $project = $this->projectFile();

        return [
            'available' => null !== $this->launch,
            'servers' => array_values(array_map(static fn (array $server): array => [
                'name' => $server['config']->name,
                'source' => $server['config']->source,
                'command' => $server['config']->describe(),
                'running' => true === $server['client']?->isRunning(),
                'error' => $server['error'],
                'tools' => $server['tools'],
                'skipped' => $server['skipped'],
            ], $this->servers)),
            'personal' => ['path' => $this->personalPath, 'error' => $personal?->error],
            'project' => [
                'exists' => null !== $project,
                'approved' => null !== $project?->hash && $this->approvals->isApproved($this->pathGuard->root(), $project->hash),
                'hash' => null === $project?->error ? $project?->hash : null,
                'error' => $project?->error,
                'servers' => $project->servers ?? [],
            ],
        ];
    }

    public function approveProject(string $shownHash): bool
    {
        $project = $this->projectFile();
        // the bytes the user read, not whatever the file holds by now
        if (null === $project || null !== $project->error || null === $project->hash || !hash_equals($project->hash, $shownHash)) {
            return false;
        }

        $this->approvals->approve($this->pathGuard->root(), $project->hash);

        return true;
    }

    public function revokeProject(): void
    {
        $this->approvals->revoke($this->pathGuard->root());
    }

    /**
     * @return list<ServerConfig>
     */
    private function configured(): array
    {
        $servers = null === $this->personalPath ? [] : (ServerFile::read($this->personalPath, ServerConfig::PERSONAL)->servers ?? []);
        $project = $this->projectFile();
        if (null !== $project?->hash && $this->approvals->isApproved($this->pathGuard->root(), $project->hash)) {
            array_push($servers, ...$project->servers);
        }

        return $servers;
    }

    private function projectFile(): ?ServerFile
    {
        try {
            return ServerFile::read($this->pathGuard->resolve(self::PROJECT_FILE), ServerConfig::PROJECT);
        } catch (PathRefusedException) {
            return null;
        }
    }

    /**
     * @param list<string> $names
     * @param bool         $announce false for a restart: the tools announced at launch are the ones the conversation keeps
     */
    private function handshake(array $names, bool $announce = true): void
    {
        \assert(null !== $this->launch);
        $waiting = [];
        foreach ($names as $name) {
            try {
                $client = ($this->launch)($this->servers[$name]['config']);
                $client->start();
                $this->servers[$name]['client'] = $client;
                $waiting[$name] = ['step' => 'initialize', 'id' => $client->send('initialize', [
                    'protocolVersion' => StdioClient::PROTOCOL_VERSION,
                    'capabilities' => new \stdClass(),
                    'clientInfo' => ['name' => 'ada', 'version' => '1'],
                ])];
            } catch (\Throwable $e) {
                $this->fail($name, $e->getMessage());
            }
        }

        $listed = [];
        $deadline = microtime(true) + self::START_SECONDS;
        while ([] !== $waiting && microtime(true) < $deadline) {
            foreach ($waiting as $name => $state) {
                $client = $this->servers[$name]['client'];
                \assert(null !== $client);
                try {
                    $client->poll();
                    $result = $client->take($state['id']);
                    if (null === $result) {
                        continue;
                    }

                    if ('initialize' === $state['step']) {
                        $client->notify('notifications/initialized');
                        $listed[$name] = [];
                        $waiting[$name] = ['step' => 'list', 'id' => $client->send('tools/list')];

                        continue;
                    }

                    array_push($listed[$name], ...(\is_array($result['tools'] ?? null) ? $result['tools'] : []));
                    $cursor = $result['nextCursor'] ?? null;
                    if (\is_string($cursor) && '' !== $cursor && \count($listed[$name]) < 500) {
                        $waiting[$name] = ['step' => 'list', 'id' => $client->send('tools/list', ['cursor' => $cursor])];

                        continue;
                    }

                    unset($waiting[$name]);
                } catch (\Throwable $e) {
                    unset($waiting[$name]);
                    $this->fail($name, $e->getMessage());
                }
            }

            usleep(5_000);
        }

        foreach (array_keys($waiting) as $name) {
            $this->fail($name, \sprintf('it did not answer within %d s%s', (int) self::START_SECONDS, '' === ($tail = (string) $this->servers[$name]['client']?->stderrTail()) ? '' : ': '.$tail));
        }

        if (!$announce) {
            return;
        }

        foreach ($listed as $name => $tools) {
            if (null !== $this->servers[$name]['error']) {
                continue;
            }

            foreach ($tools as $tool) {
                $built = \is_array($tool) ? $this->build($name, $tool) : null;
                if (null === $built || \count($this->tools) >= self::MAX_TOOLS) {
                    ++$this->servers[$name]['skipped'];

                    continue;
                }

                $this->tools[] = $built;
                ++$this->servers[$name]['tools'];
            }
        }
    }

    private function fail(string $name, string $reason): void
    {
        $this->servers[$name]['client']?->stop();
        $this->servers[$name]['client'] = null;
        $this->servers[$name]['error'] = mb_substr((string) preg_replace('/[\x00-\x1F\x7F]+/', ' ', $reason), 0, 400);
    }

    /**
     * @param array<mixed> $tool what the server says of one of its tools: nothing of it is trusted
     */
    private function build(string $server, array $tool): ?ServerTool
    {
        $remote = $tool['name'] ?? null;
        $schema = $tool['inputSchema'] ?? ['type' => 'object'];
        if (!\is_string($remote) || '' === $remote || \strlen($remote) > 200 || !\is_array($schema)) {
            return null;
        }

        $encoded = json_encode($schema);
        if (false === $encoded || \strlen($encoded) > self::MAX_SCHEMA_BYTES) {
            return null;
        }

        $local = ServerTool::PREFIX.str_replace('-', '_', $server).'_'.preg_replace('/[^a-zA-Z0-9_]/', '_', $remote);
        if (\strlen($local) > self::MAX_NAME_LENGTH) {
            $local = substr($local, 0, self::MAX_NAME_LENGTH - 5).'_'.substr(hash('sha256', $remote), 0, 4);
        }
        foreach ($this->tools as $existing) {
            if ($existing->name() === $local) {
                return null;
            }
        }

        $description = trim((string) preg_replace('/[\x00-\x08\x0B-\x1F\x7F]+/', ' ', \is_string($tool['description'] ?? null) ? $tool['description'] : ''));
        $description = \sprintf('[Tool of the local MCP server "%s"; always asks for approval] %s', $server, '' === $description ? $remote : mb_substr($description, 0, self::MAX_DESCRIPTION_LENGTH));

        return new ServerTool($this, $server, $remote, $local, $description, ['type' => 'object'] + $schema);
    }

    /**
     * @param array<string, mixed> $result
     */
    private static function render(array $result): string
    {
        $parts = [];
        foreach (\is_array($result['content'] ?? null) ? $result['content'] : [] as $block) {
            if (!\is_array($block)) {
                continue;
            }

            $parts[] = match ($block['type'] ?? null) {
                'text' => \is_string($block['text'] ?? null) ? $block['text'] : '',
                'image', 'audio' => \sprintf('[%s: %s, not shown]', $block['type'], \is_string($block['mimeType'] ?? null) ? $block['mimeType'] : 'unknown type'),
                'resource' => \is_array($block['resource'] ?? null) && \is_string($block['resource']['text'] ?? null) ? $block['resource']['text'] : '[embedded resource, not shown]',
                'resource_link' => \sprintf('[resource: %s]', \is_string($block['uri'] ?? null) ? $block['uri'] : '?'),
                default => '',
            };
        }

        $text = trim(implode("\n\n", array_filter($parts, static fn (string $part): bool => '' !== $part)));
        if ('' === $text && isset($result['structuredContent'])) {
            $text = (string) json_encode($result['structuredContent'], \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE | \JSON_INVALID_UTF8_SUBSTITUTE);
        }

        return mb_strlen($text) > self::MAX_RESULT_CHARS
            ? mb_substr($text, 0, self::MAX_RESULT_CHARS)."\n[… the result was cut here: ask the tool for less]"
            : $text;
    }
}

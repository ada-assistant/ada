<?php

declare(strict_types=1);

/*
 * This file is part of the Ada application.
 *
 * (c) Loïc Sapone <loic@sapone.fr>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace App\Mcp;

use App\Mcp\Exception\McpException;
use Mcp\Client\Client;
use Mcp\Client\Exception\ExceptionInterface;
use Mcp\Client\Transport\TransportInterface;
use Mcp\Schema\Result\CallToolResult;
use Mcp\Schema\Tool as SdkTool;

/**
 * A lazy wrapper around one Mcp\Client: nothing is sent over the wire until the first real call,
 * so building one for every enabled source (McpCatalog::tools(), called on every input-processor
 * pass) costs nothing when a source is never actually invoked in the turn.
 *
 * Not a service — App\Mcp\McpConnectionFactory builds one per RemoteToolSourceInterface (an
 * App\Entity\UserDevice over the Mercure reverse transport), held by App\Mcp\McpConnectionPool. Excluded from the App\ service resource in
 * config/services.yaml, same reasoning as src/Ai/Toolbox/ (the bare class has no injectable
 * $source/$client/$transport).
 */
class McpConnection
{
    private bool $connected = false;

    public function __construct(
        private readonly RemoteToolSourceInterface $source,
        private readonly Client $client,
        private readonly TransportInterface $transport,
    ) {
    }

    public function instructions(): ?string
    {
        $this->connect();

        return $this->client->getInstructions();
    }

    /**
     * @return list<SdkTool>
     */
    public function tools(): array
    {
        $this->connect();

        $tools = [];
        $cursor = null;
        do {
            $page = $this->guard(fn () => $this->client->listTools($cursor));
            foreach ($page->tools as $tool) {
                $tools[] = $tool;
            }
            $cursor = $page->nextCursor;
        } while (null !== $cursor);

        return $tools;
    }

    /**
     * @param array<string, mixed> $arguments
     */
    public function call(string $name, array $arguments): CallToolResult
    {
        $this->connect();

        return $this->guard(fn () => $this->client->callTool($name, $arguments));
    }

    public function disconnect(): void
    {
        if (!$this->connected) {
            return;
        }

        $this->client->disconnect();
        $this->connected = false;
    }

    private function connect(): void
    {
        if ($this->connected) {
            return;
        }

        try {
            $this->client->connect($this->transport);
        } catch (ExceptionInterface $e) {
            throw McpException::connectFailed($this->source, $e);
        }

        $this->connected = true;
    }

    /**
     * @template T
     *
     * @param callable(): T $fn
     *
     * @return T
     */
    private function guard(callable $fn): mixed
    {
        try {
            return $fn();
        } catch (ExceptionInterface $e) {
            throw McpException::requestFailed($this->source, $e);
        }
    }
}

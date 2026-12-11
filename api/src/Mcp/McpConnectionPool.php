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

use Symfony\Contracts\Service\ResetInterface;

/**
 * One App\Mcp\McpConnection per source, reused across a request/turn so a conversation calling
 * the same remote tool source twice does not renegotiate the handshake twice. ResetInterface
 * matters in worker-chat: the kernel is reset between messages, and a connection must not survive
 * that — same rationale as every other per-request cache in App\Ai (ConversationContext,
 * SetupAwareToolRegistry).
 */
class McpConnectionPool implements ResetInterface
{
    /** @var array<string, McpConnection> */
    private array $connections = [];

    public function __construct(private readonly McpConnectionFactory $factory)
    {
    }

    public function for(RemoteToolSourceInterface $source): McpConnection
    {
        $id = $source->getId();
        \assert(null !== $id);

        // keyed by the source's tool prefix too: two source types would have independent
        // auto-increment sequences
        $key = $source->toolPrefix().':'.$id;

        return $this->connections[$key] ??= $this->factory->create($source);
    }

    public function reset(): void
    {
        foreach ($this->connections as $connection) {
            $connection->disconnect();
        }

        $this->connections = [];
    }
}

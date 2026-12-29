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

use App\Ai\ConversationContext;
use App\Ai\Streaming\ChatCancellation;
use App\Ai\Subagent\SubagentScope;
use App\Entity\McpConnector;
use App\Entity\UserDevice;
use App\Mcp\Http\McpHttpClient;
use App\Mcp\Transport\DeviceRpcPublisher;
use App\Mcp\Transport\ReverseTransport;
use App\Messenger\ChatTurnLock;
use App\Repository\DeviceRpcCallRepository;
use GuzzleHttp\Psr7\HttpFactory;
use Mcp\Client\Client;
use Mcp\Client\Transport\HttpTransport;
use Mcp\Schema\Enum\ProtocolVersion;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Builds an unconnected App\Mcp\McpConnection from a RemoteToolSourceInterface — the one place
 * that knows which transport a concrete source needs: the Mercure reverse transport for an
 * App\Entity\UserDevice (see App\Mcp\Transport\ReverseTransport), streamable HTTP for an
 * App\Entity\McpConnector.
 */
class McpConnectionFactory
{
    // reported to the server during the handshake, cosmetic only
    private const string CLIENT_NAME = 'ada';
    private const string CLIENT_VERSION = '1.0';

    public function __construct(
        private readonly LoggerInterface $logger,
        private readonly ConversationContext $conversationContext,
        private readonly DeviceRpcCallRepository $rpcCalls,
        private readonly DeviceRpcPublisher $rpcPublisher,
        private readonly ChatCancellation $cancellation,
        #[Target('publicClient')] private readonly HttpClientInterface $publicClient,
        private readonly McpTokenProvider $tokens,
        private readonly ?ChatTurnLock $turnLock = null,
        private readonly ?SubagentScope $subagentScope = null,
        #[Autowire('%env(int:ada:ADA_DEVICE_CALL_TIMEOUT)%')]
        private readonly int $callTimeout = 60,
        #[Autowire('%env(float:ada:ADA_DEVICE_TURN_BUDGET)%')]
        private readonly float $turnBudget = 300.0,
    ) {
    }

    public function create(RemoteToolSourceInterface $source): McpConnection
    {
        return match (true) {
            $source instanceof UserDevice => $this->createForDevice($source),
            $source instanceof McpConnector => $this->createForConnector($source),
            default => throw new \LogicException(\sprintf('Unsupported remote tool source "%s".', $source::class)),
        };
    }

    private function createForConnector(McpConnector $connector): McpConnection
    {
        $factory = new HttpFactory();
        $transport = new HttpTransport(
            (string) $connector->getUrl(),
            [],
            new McpHttpClient($connector, $this->publicClient, $this->tokens, $this->logger),
            $factory,
            $factory,
            $this->logger,
        );

        $client = Client::builder()
            ->setClientInfo(self::CLIENT_NAME, self::CLIENT_VERSION)
            ->setInitTimeout(15)
            ->setRequestTimeout(60)
            // a connector is retried by the user hitting refresh, not by silently doubling the
            // outbound requests of every failure
            ->setMaxRetries(0)
            ->setLogger($this->logger)
            ->build();

        return new McpConnection($connector, $client, $transport);
    }

    private function createForDevice(UserDevice $device): McpConnection
    {
        $conversation = $this->conversationContext->requireConversation();
        $conversationId = $conversation->getId();
        \assert(null !== $conversationId);

        $transport = new ReverseTransport(
            $device,
            $this->rpcCalls,
            $this->rpcPublisher,
            $this->cancellation,
            $conversationId,
            $this->turnBudget,
            session: $conversation->getDeviceSession(),
            conversationUuid: (string) $conversation->getUuid(),
            turnLock: $this->turnLock,
            subagentScope: $this->subagentScope,
            logger: $this->logger,
            callTimeout: $this->callTimeout,
        );

        $client = Client::builder()
            ->setClientInfo(self::CLIENT_NAME, self::CLIENT_VERSION)
            ->setInitTimeout($this->callTimeout)
            ->setRequestTimeout($this->callTimeout)
            // never retried: the turn budget (turn_budget, ChatCancellation) already
            // decides when to give up — a silent retry would only spend more of that same budget
            ->setMaxRetries(0)
            // the CLI only speaks the handshake era: skip the modern "server/discover" probe
            ->setProtocolVersion(ProtocolVersion::V2025_11_25)
            ->setLogger($this->logger)
            ->build();

        return new McpConnection($device, $client, $transport, (float) $this->callTimeout);
    }
}

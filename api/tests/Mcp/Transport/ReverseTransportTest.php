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

namespace App\Tests\Mcp\Transport;

use App\Ai\Streaming\ChatCancellation;
use App\Ai\Subagent\SubagentScope;
use App\Entity\DeviceSession;
use App\Entity\User;
use App\Entity\UserDevice;
use App\Mcp\Exception\McpException;
use App\Mcp\McpConnection;
use App\Mcp\Transport\DeviceRpcPublisher;
use App\Mcp\Transport\ReverseTransport;
use App\Messenger\ChatTurnLock;
use App\Repository\DeviceRpcCallRepository;
use App\Tests\Double\RecordingLogger;
use Mcp\Client\Client;
use Mcp\Client\Exception\ConnectionException;
use Mcp\Schema\Content\TextContent;
use Mcp\Schema\Enum\ProtocolVersion;
use Mcp\Schema\Result\CallToolResult;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Mercure\HubInterface;

/**
 * The proof that a device can be a remote tool source: a real Mcp\Client, wired with ReverseTransport, must be able
 * to complete a real `initialize` handshake and a real `tools/call` against nothing but a fake
 * mailbox — proving the vendor SDK's own request/response correlation (Mcp\Client\Protocol,
 * Mcp\Client\State\ClientState) works unmodified over a polled table instead of an SSE stream.
 *
 * The fake device answers synchronously, inside App\Repository\DeviceRpcCallRepository::create()
 * itself — a real CLI would answer from a different process, milliseconds later, but the
 * mechanism ReverseTransport relies on (poll device_rpc_call on every tick, feed a found response
 * back into BaseTransport::handleMessage()) is exactly the same either way.
 */
final class ReverseTransportTest extends TestCase
{
    /** @var array<string, string> requestId => raw JSON-RPC response, filled as the fake device "answers" */
    private array $deviceResponses = [];

    /** @var list<string> every request id a mailbox row was created under */
    private array $createdIds = [];

    protected function setUp(): void
    {
        $this->deviceResponses = [];
        $this->createdIds = [];
    }

    public function testInitializeAndToolCallRoundTripThroughAFakeDevice(): void
    {
        $device = $this->device();
        $transport = $this->transportFor($device);

        $client = Client::builder()
            ->setClientInfo('ada-test', '1.0')
            ->setInitTimeout(5)
            ->setRequestTimeout(5)
            ->setMaxRetries(0)
            ->setProtocolVersion(ProtocolVersion::V2025_11_25)
            ->build();

        $client->connect($transport);

        $result = $client->callTool('search', ['q' => 'ping']);

        self::assertInstanceOf(CallToolResult::class, $result);
        self::assertFalse($result->isError);
        self::assertInstanceOf(TextContent::class, $result->content[0]);
        self::assertSame('hello from the device', $result->content[0]->text);

        $client->disconnect();
    }

    /**
     * A device's request ids only ever count up within a single Mcp\Client connection — a fresh
     * connection (App\Mcp\McpConnectionPool::reset() between Messenger messages) restarts its own
     * ClientState counter at 1, so a device's second turn legitimately reuses the same ids as its
     * first. App\Repository\DeviceRpcCallRepository::create() and
     * App\Mcp\Transport\ReverseTransport::pollResponses()'s deleteAnswered() call are what make
     * that safe against the real `UNIQUE(device_id, request_id)` constraint (see
     * DeviceRpcCallRepositoryTest for the constraint itself); this proves the transport/client
     * round trip still completes correctly across two such connections.
     */
    public function testTwoConsecutiveConnectionsBothReusingTheSameRequestIdsSucceed(): void
    {
        $device = $this->device();

        $rpcCalls = $this->createStub(DeviceRpcCallRepository::class);
        $rpcCalls->method('create')->willReturnCallback(function (UserDevice $d, string $requestId, array $request): void {
            $this->deviceResponses[$requestId] = $this->fakeDeviceAnswer($requestId, $request);
        });
        $rpcCalls->method('pollResponse')->willReturnCallback(fn (int $deviceId, string $requestId): ?string => $this->deviceResponses[$requestId] ?? null);
        $rpcCalls->method('deleteAnswered')->willReturnCallback(function (int $deviceId, string $requestId): void {
            unset($this->deviceResponses[$requestId]);
        });

        $publisher = new DeviceRpcPublisher($this->hubCapturingPublishedUpdates());
        $cancellation = new ChatCancellation(new ArrayAdapter());

        foreach (['first turn', 'second turn'] as $turn) {
            $transport = new ReverseTransport($device, $rpcCalls, $publisher, $cancellation, conversationId: 1, turnBudgetRemaining: 60.0, pollIntervalSeconds: 0.02);
            $client = Client::builder()->setInitTimeout(5)->setRequestTimeout(5)->setMaxRetries(0)->setProtocolVersion(ProtocolVersion::V2025_11_25)->build();

            $client->connect($transport);
            $result = $client->callTool('search', ['q' => 'ping']);

            self::assertInstanceOf(CallToolResult::class, $result, $turn);
            self::assertFalse($result->isError, $turn);

            $client->disconnect();
        }
    }

    /**
     * Two workers serving two sessions of one device each count from 1: the ids the mailbox sees
     * must still never meet, or one connection would erase the other's pending row.
     */
    public function testTwoLiveConnectionsOfOneDeviceNeverShareAMailboxId(): void
    {
        $device = $this->device();
        $clients = [];

        foreach ([1, 2] as $worker) {
            $client = Client::builder()->setInitTimeout(5)->setRequestTimeout(5)->setMaxRetries(0)->setProtocolVersion(ProtocolVersion::V2025_11_25)->build();
            $client->connect($this->transportFor($device));
            $clients[$worker] = $client;
        }

        foreach ($clients as $worker => $client) {
            $result = $client->callTool('search', ['q' => 'ping']);
            self::assertInstanceOf(CallToolResult::class, $result, 'worker '.$worker);
            self::assertFalse($result->isError);
        }

        // initialize + tools/call on each connection, all four under a different id
        self::assertCount(4, $this->createdIds);
        self::assertCount(4, array_unique($this->createdIds));
        foreach ($this->createdIds as $id) {
            self::assertMatchesRegularExpression('/^[0-9a-f]{32}$/', $id);
        }

        foreach ($clients as $client) {
            $client->disconnect();
        }
    }

    public function testTheTurnLockIsRefreshedWhileACallWaits(): void
    {
        $turnLock = $this->createMock(ChatTurnLock::class);
        $turnLock->expects(self::atLeastOnce())->method('refresh');

        $client = Client::builder()->setInitTimeout(5)->setRequestTimeout(5)->setMaxRetries(0)->setProtocolVersion(ProtocolVersion::V2025_11_25)->build();
        $client->connect($this->transportFor($this->device(), $turnLock));
        $client->disconnect();
    }

    public function testADeviceThatNeverAnswersInitializeFailsTheConnection(): void
    {
        $device = $this->device();

        // no "create" callback ever resolves a response: pollResponse() always comes back empty
        $rpcCalls = $this->createStub(DeviceRpcCallRepository::class);
        $rpcCalls->method('pollResponse')->willReturn(null);

        $publisher = new DeviceRpcPublisher($this->createStub(HubInterface::class));
        $cancellation = new ChatCancellation(new ArrayAdapter());

        // a 1s SDK timeout, polled every 50ms — the assertion below must resolve well under the
        // suite's usual test timeout
        $transport = new ReverseTransport($device, $rpcCalls, $publisher, $cancellation, conversationId: 1, turnBudgetRemaining: 60.0, pollIntervalSeconds: 0.05);

        $client = Client::builder()->setInitTimeout(1)->setRequestTimeout(1)->setMaxRetries(0)->build();

        $this->expectException(ConnectionException::class);
        $client->connect($transport);
    }

    // C18: Stop must interrupt a device wait, not just a stream (SubagentToolFilterRoundProcessor's
    // own rationale). The SDK's own request timeout is set generously (5s) so a fast failure here
    // proves cancellation won, not the timeout.
    public function testCancellationDuringTheWaitFailsTheCallPromptly(): void
    {
        $device = $this->device();

        $rpcCalls = $this->createStub(DeviceRpcCallRepository::class);
        $rpcCalls->method('pollResponse')->willReturn(null);

        $publisher = new DeviceRpcPublisher($this->createStub(HubInterface::class));
        $cancellation = new ChatCancellation(new ArrayAdapter());
        $cancellation->request(1);

        $transport = new ReverseTransport($device, $rpcCalls, $publisher, $cancellation, conversationId: 1, turnBudgetRemaining: 60.0, pollIntervalSeconds: 0.02);

        $client = Client::builder()->setInitTimeout(5)->setRequestTimeout(5)->setMaxRetries(0)->build();

        $start = microtime(true);
        try {
            $client->connect($transport);
            self::fail('Expected a ConnectionException.');
        } catch (ConnectionException $e) {
            self::assertStringContainsString('Cancelled', $e->getMessage());
        }
        self::assertLessThan(1.0, microtime(true) - $start);
    }

    public function testACommandGivenMoreTimeThanAnOrdinaryCallIsWaitedFor(): void
    {
        $device = $this->device();
        $answerAt = null;
        $rpcCalls = $this->createStub(DeviceRpcCallRepository::class);
        $rpcCalls->method('create')->willReturnCallback(function (UserDevice $d, string $requestId, array $request) use (&$answerAt): void {
            // the handshake is answered at once, the command two seconds later: past the one-second patience
            $this->deviceResponses[$requestId] = $this->fakeDeviceAnswer($requestId, $request);
            $answerAt = 'tools/call' === $request['method'] ? microtime(true) + 2.0 : 0.0;
        });
        $rpcCalls->method('pollResponse')->willReturnCallback(function (int $deviceId, string $requestId) use (&$answerAt): ?string {
            return microtime(true) >= $answerAt ? ($this->deviceResponses[$requestId] ?? null) : null;
        });
        $transport = new ReverseTransport($device, $rpcCalls, new DeviceRpcPublisher($this->hubCapturingPublishedUpdates()), new ChatCancellation(new ArrayAdapter()), conversationId: 1, turnBudgetRemaining: 60.0, pollIntervalSeconds: 0.02);
        $client = Client::builder()->setInitTimeout(1)->setRequestTimeout(1)->setMaxRetries(0)->setProtocolVersion(ProtocolVersion::V2025_11_25)->build();

        $result = (new McpConnection($device, $client, $transport, 1.0))->call('shell_run', ['command' => 'make test', 'timeout' => 30]);

        self::assertFalse($result->isError);
    }

    public function testAnOrdinaryCallKeepsTheUsualPatience(): void
    {
        $device = $this->device();
        $rpcCalls = $this->createStub(DeviceRpcCallRepository::class);
        $rpcCalls->method('create')->willReturnCallback(function (UserDevice $d, string $requestId, array $request): void {
            if ('initialize' === $request['method']) {
                $this->deviceResponses[$requestId] = $this->fakeDeviceAnswer($requestId, $request);
            }
        });
        $rpcCalls->method('pollResponse')->willReturnCallback(fn (int $deviceId, string $requestId): ?string => $this->deviceResponses[$requestId] ?? null);
        $transport = new ReverseTransport($device, $rpcCalls, new DeviceRpcPublisher($this->hubCapturingPublishedUpdates()), new ChatCancellation(new ArrayAdapter()), conversationId: 1, turnBudgetRemaining: 60.0, pollIntervalSeconds: 0.02);
        $client = Client::builder()->setInitTimeout(1)->setRequestTimeout(1)->setMaxRetries(0)->setProtocolVersion(ProtocolVersion::V2025_11_25)->build();
        $deleted = [];
        $rpcCalls->method('deleteAnswered')->willReturnCallback(static function (int $deviceId, string $requestId) use (&$deleted): void {
            $deleted[] = $requestId;
        });
        $connection = new McpConnection($device, $client, $transport, 1.0);

        $start = microtime(true);
        try {
            // a command given less than the usual patience does not shorten it either
            $connection->call('shell_run', ['command' => 'true', 'timeout' => 0]);
            self::fail('The call should have timed out.');
        } catch (McpException) {
            self::assertLessThan(4.0, microtime(true) - $start);
        }
        // nobody waits for it any more: a terminal back from a dropped stream must not be handed it
        self::assertCount(2, $deleted, 'the answered handshake, then the abandoned call');
    }

    // C18: the turn budget guards the redelivery timeout — an exhausted budget must fail the call
    // without waiting for the SDK's own (much larger) request timeout.
    public function testAnExhaustedTurnBudgetFailsTheCallPromptly(): void
    {
        $device = $this->device();

        $rpcCalls = $this->createStub(DeviceRpcCallRepository::class);
        $rpcCalls->method('pollResponse')->willReturn(null);

        $publisher = new DeviceRpcPublisher($this->createStub(HubInterface::class));
        $cancellation = new ChatCancellation(new ArrayAdapter());

        $transport = new ReverseTransport($device, $rpcCalls, $publisher, $cancellation, conversationId: 1, turnBudgetRemaining: 0.01, pollIntervalSeconds: 0.05);

        $client = Client::builder()->setInitTimeout(5)->setRequestTimeout(5)->setMaxRetries(0)->build();

        $start = microtime(true);
        try {
            $client->connect($transport);
            self::fail('Expected a ConnectionException.');
        } catch (ConnectionException $e) {
            self::assertStringContainsString('budget', $e->getMessage());
        }
        self::assertLessThan(1.0, microtime(true) - $start);
    }

    /**
     * The bug this guards against: the budget used to be decremented by a fixed
     * `pollIntervalSeconds` once per loop iteration, assuming every iteration takes exactly that
     * long — understating real elapsed time by however long pollResponses()'s own DB round-trip
     * takes. A deadline computed once from the wall clock cannot drift that way, however slow each
     * poll turns out to be.
     */
    public function testTheDeadlineIsMeasuredByWallClockNotByIterationCount(): void
    {
        $device = $this->device();

        $pollDelaySeconds = 0.03;
        $rpcCalls = $this->createStub(DeviceRpcCallRepository::class);
        $rpcCalls->method('pollResponse')->willReturnCallback(static function () use ($pollDelaySeconds): ?string {
            usleep((int) ($pollDelaySeconds * 1_000_000));

            return null;
        });

        $publisher = new DeviceRpcPublisher($this->createStub(HubInterface::class));
        $cancellation = new ChatCancellation(new ArrayAdapter());

        $logger = new RecordingLogger();

        // budget alone (0.05s) fits well under 1s; the old per-iteration accounting only ever
        // "spent" pollIntervalSeconds (0.01s) per loop while each loop actually cost
        // pollDelaySeconds (0.03s) more than that — over enough iterations that drift alone would
        // have pushed this well past 1s.
        $transport = new ReverseTransport($device, $rpcCalls, $publisher, $cancellation, conversationId: 1, turnBudgetRemaining: 0.05, pollIntervalSeconds: 0.01, logger: $logger);

        $client = Client::builder()->setInitTimeout(5)->setRequestTimeout(5)->setMaxRetries(0)->build();

        $start = microtime(true);
        try {
            $client->connect($transport);
            self::fail('Expected a ConnectionException.');
        } catch (ConnectionException $e) {
            self::assertStringContainsString('budget', $e->getMessage());
        }
        self::assertLessThan(1.0, microtime(true) - $start);

        // the budget running out must leave a trace naming the device, or a silent offline tool is undebuggable
        self::assertNotSame([], $logger->at('warning'));
        self::assertStringContainsString('budget', $logger->records[0]['message']);
        self::assertArrayHasKey('device_id', $logger->records[0]['context']);
    }

    public function testASessionBoundCallGoesToTheSessionTopicAndSaysWhoItIsFor(): void
    {
        $device = $this->device();
        $session = new DeviceSession($device, \Symfony\Component\Uid\Uuid::v7());
        $stored = [];
        $captured = [];

        $rpcCalls = $this->createStub(DeviceRpcCallRepository::class);
        $rpcCalls->method('create')->willReturnCallback(function (UserDevice $d, string $requestId, array $request) use (&$stored): void {
            $stored[] = $request;
            $this->deviceResponses[$requestId] = $this->fakeDeviceAnswer($requestId, $request);
        });
        $rpcCalls->method('pollResponse')->willReturnCallback(fn (int $deviceId, string $requestId): ?string => $this->deviceResponses[$requestId] ?? null);
        $hub = $this->createStub(HubInterface::class);
        $hub->method('publish')->willReturnCallback(static function (\Symfony\Component\Mercure\Update $update) use (&$captured): string {
            $captured[] = $update;

            return 'id';
        });

        $transport = new ReverseTransport($device, $rpcCalls, new DeviceRpcPublisher($hub), new ChatCancellation(new ArrayAdapter()), conversationId: 1, turnBudgetRemaining: 60.0, pollIntervalSeconds: 0.02, session: $session, conversationUuid: 'conv-uuid', callTimeout: 60);
        $client = Client::builder()->setInitTimeout(5)->setRequestTimeout(5)->setMaxRetries(0)->setProtocolVersion(ProtocolVersion::V2025_11_25)->build();
        $client->connect($transport);
        $client->callTool('search', ['q' => 'ping']);
        $client->disconnect();

        $topic = \sprintf('user/1/device/%s/session/%s', $device->getPublicId(), $session->getPublicId());
        foreach ($captured as $update) {
            self::assertSame([$topic], $update->getTopics());
            self::assertTrue($update->isPrivate());
        }
        $calls = array_values(array_filter($stored, static fn (array $r): bool => 'tools/call' === ($r['method'] ?? null)));
        self::assertCount(1, $calls);
        self::assertSame((string) $session->getPublicId(), $calls[0]['params']['_meta']['ada/session']);
        self::assertSame('conv-uuid', $calls[0]['params']['_meta']['ada/conversation']);
        self::assertSame(60, $calls[0]['params']['_meta']['ada/timeout']);
        $initialize = array_values(array_filter($stored, static fn (array $r): bool => 'initialize' === ($r['method'] ?? null)));
        self::assertArrayNotHasKey('ada/session', $initialize[0]['params']['_meta'] ?? []);
    }

    public function testACallMadeInsideADelegatedSubTaskSaysSoToTheDevice(): void
    {
        $scope = new SubagentScope();
        $stored = [];
        $rpcCalls = $this->createStub(DeviceRpcCallRepository::class);
        $rpcCalls->method('create')->willReturnCallback(function (UserDevice $d, string $requestId, array $request) use (&$stored): void {
            $stored[] = $request;
            $this->deviceResponses[$requestId] = $this->fakeDeviceAnswer($requestId, $request);
        });
        $rpcCalls->method('pollResponse')->willReturnCallback(fn (int $deviceId, string $requestId): ?string => $this->deviceResponses[$requestId] ?? null);
        $hub = $this->createStub(HubInterface::class);
        $hub->method('publish')->willReturn('id');

        $transport = new ReverseTransport($this->device(), $rpcCalls, new DeviceRpcPublisher($hub), new ChatCancellation(new ArrayAdapter()), conversationId: 1, turnBudgetRemaining: 60.0, pollIntervalSeconds: 0.02, subagentScope: $scope);
        $client = Client::builder()->setInitTimeout(5)->setRequestTimeout(5)->setMaxRetries(0)->setProtocolVersion(ProtocolVersion::V2025_11_25)->build();
        $client->connect($transport);
        $client->callTool('search', ['q' => 'by the turn']);
        $scope->enter();
        $client->callTool('search', ['q' => 'by the sub-task']);
        $scope->leave();
        $client->disconnect();

        $calls = array_values(array_filter($stored, static fn (array $r): bool => 'tools/call' === ($r['method'] ?? null)));
        self::assertCount(2, $calls);
        self::assertArrayNotHasKey('ada/subagent', $calls[0]['params']['_meta'] ?? []);
        self::assertTrue($calls[1]['params']['_meta']['ada/subagent']);
    }

    public function testPublishedUpdatesArePrivate(): void
    {
        $device = $this->device();
        $captured = [];

        $hub = $this->createStub(HubInterface::class);
        $hub->method('publish')->willReturnCallback(static function (\Symfony\Component\Mercure\Update $update) use (&$captured): string {
            $captured[] = $update;

            return 'id';
        });

        $publisher = new DeviceRpcPublisher($hub);
        $publisher->publish($device, '{"jsonrpc":"2.0","id":1,"method":"tools/call"}');

        self::assertCount(1, $captured);
        self::assertTrue($captured[0]->isPrivate());
        self::assertSame([\sprintf('user/1/device/%s', $device->getPublicId())], $captured[0]->getTopics());
    }

    private function transportFor(UserDevice $device, ?ChatTurnLock $turnLock = null): ReverseTransport
    {
        $rpcCalls = $this->createStub(DeviceRpcCallRepository::class);
        $rpcCalls->method('create')->willReturnCallback(function (UserDevice $d, string $requestId, array $request): void {
            $this->createdIds[] = $requestId;
            $this->deviceResponses[$requestId] = $this->fakeDeviceAnswer($requestId, $request);
        });
        $rpcCalls->method('pollResponse')->willReturnCallback(fn (int $deviceId, string $requestId): ?string => $this->deviceResponses[$requestId] ?? null);

        $publisher = new DeviceRpcPublisher($this->hubCapturingPublishedUpdates());
        $cancellation = new ChatCancellation(new ArrayAdapter());

        return new ReverseTransport($device, $rpcCalls, $publisher, $cancellation, conversationId: 1, turnBudgetRemaining: 60.0, pollIntervalSeconds: 0.02, turnLock: $turnLock);
    }

    private function device(): UserDevice
    {
        $device = (new UserDevice())
            ->setUser((new User())->setEmail('jane@example.com'))
            ->setName('MacBook Pro')
            ->setSlug('macbook-pro')
            ->setPlatform('darwin')
            ->setTokenHash('hash')
        ;
        (new \ReflectionProperty(UserDevice::class, 'id'))->setValue($device, 7);
        (new \ReflectionProperty(User::class, 'id'))->setValue($device->getUser(), 1);

        return $device;
    }

    /**
     * @param array<string, mixed> $request
     */
    private function fakeDeviceAnswer(string $requestId, array $request): string
    {
        $result = match ($request['method'] ?? null) {
            'initialize' => [
                'protocolVersion' => '2025-11-25',
                'capabilities' => [],
                'serverInfo' => ['name' => 'ada-cli-test', 'version' => '1.0'],
            ],
            'tools/call' => [
                'content' => [['type' => 'text', 'text' => 'hello from the device']],
                'isError' => false,
            ],
            default => throw new \LogicException(\sprintf('Unexpected method "%s" sent to the fake device.', $request['method'] ?? '?')),
        };

        return json_encode(['jsonrpc' => '2.0', 'id' => $request['id'], 'result' => $result], \JSON_THROW_ON_ERROR);
    }

    private function hubCapturingPublishedUpdates(): HubInterface
    {
        $hub = $this->createStub(HubInterface::class);
        $hub->method('publish')->willReturn('id');

        return $hub;
    }
}

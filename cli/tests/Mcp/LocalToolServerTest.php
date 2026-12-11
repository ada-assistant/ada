<?php

declare(strict_types=1);

namespace Ada\Cli\Tests\Mcp;

use Ada\Cli\Mcp\ConversationHandle;
use Ada\Cli\Mcp\LocalToolServer;
use Ada\Cli\Mcp\ToolCallHandler;
use Ada\Cli\Mcp\ToolRegistry;
use Ada\Cli\Policy\ApprovalLedger;
use Ada\Cli\Policy\AuditLog;
use Ada\Cli\Policy\CommandPolicy;
use Ada\Cli\Policy\LocalPolicy;
use PHPUnit\Framework\TestCase;

/**
 * The go/no-go for the whole hand-rolled JSON-RPC dispatch (see LocalToolServer's own docblock
 * for why `mcp/sdk`'s Server\Builder + StatelessProtocol are not used): a real `initialize`
 * request — the exact shape Mcp\Client\Protocol sends at its default, handshake-era protocol
 * revision — followed by a `tools/call`, must round-trip end to end through `handle()`.
 */
final class LocalToolServerTest extends TestCase
{
    private string $auditPath;

    protected function setUp(): void
    {
        $this->auditPath = sys_get_temp_dir().'/ada-cli-audit-'.bin2hex(random_bytes(4)).'.jsonl';
    }

    protected function tearDown(): void
    {
        @unlink($this->auditPath);
    }

    public function testInitializeAnswersTheHandshakeEraShape(): void
    {
        $server = $this->server([]);

        $response = $server->handle(json_encode([
            'jsonrpc' => '2.0',
            'id' => 1,
            'method' => 'initialize',
            'params' => ['protocolVersion' => '2025-11-25', 'capabilities' => [], 'clientInfo' => ['name' => 'ada', 'version' => '1.0']],
        ], \JSON_THROW_ON_ERROR));

        self::assertNotNull($response);
        $decoded = json_decode($response, true);

        self::assertSame(1, $decoded['id']);
        self::assertSame('2025-11-25', $decoded['result']['protocolVersion']);
        self::assertArrayHasKey('tools', $decoded['result']['capabilities']);
    }

    public function testNotificationsInitializedYieldsNoResponse(): void
    {
        $server = $this->server([]);

        $response = $server->handle(json_encode(['jsonrpc' => '2.0', 'method' => 'notifications/initialized'], \JSON_THROW_ON_ERROR));

        self::assertNull($response);
    }

    public function testToolsListExportsTheReadOnlyHint(): void
    {
        $server = $this->server([new FakeTool('fs_read', readOnly: true), new FakeTool('fs_write', readOnly: false)]);

        $response = $server->handle(json_encode(['jsonrpc' => '2.0', 'id' => 2, 'method' => 'tools/list'], \JSON_THROW_ON_ERROR));
        $decoded = json_decode((string) $response, true);

        $byName = array_column($decoded['result']['tools'], 'annotations', 'name');
        self::assertTrue($byName['fs_read']['readOnlyHint']);
        self::assertFalse($byName['fs_write']['readOnlyHint']);
    }

    public function testToolsCallRoundTripsThroughStatelessProtocol(): void
    {
        $server = $this->server([new FakeTool('fs_read', readOnly: true)]);

        $response = $server->handle(json_encode([
            'jsonrpc' => '2.0',
            'id' => 3,
            'method' => 'tools/call',
            'params' => ['name' => 'fs_read', 'arguments' => ['path' => 'a.txt']],
        ], \JSON_THROW_ON_ERROR));

        $decoded = json_decode((string) $response, true);

        self::assertFalse($decoded['result']['isError']);
        self::assertSame('text', $decoded['result']['content'][0]['type']);
        self::assertStringContainsString('"ok":true', $decoded['result']['content'][0]['text']);
    }

    public function testTheAddressInTheMetaReachesTheHandlerWhichRefusesAnotherConversation(): void
    {
        $server = $this->server([new FakeTool('fs_read', readOnly: true)]);
        $call = static fn (string $conversation): array => json_decode((string) $server->handle(json_encode([
            'jsonrpc' => '2.0',
            'id' => 3,
            'method' => 'tools/call',
            'params' => ['name' => 'fs_read', 'arguments' => ['path' => 'a.txt'], '_meta' => ['ada/session' => 'whatever', 'ada/conversation' => $conversation]],
        ], \JSON_THROW_ON_ERROR)), true);

        self::assertFalse($call('conv-1')['result']['isError']);
        self::assertTrue($call('conv-2')['result']['isError']);
    }

    public function testTheSubTaskFlagInTheMetaReachesTheHandler(): void
    {
        $server = $this->server([new FakeTool('ask_user', readOnly: true), new FakeTool('fs_read', readOnly: true)]);
        $call = static fn (string $tool, array $meta): array => json_decode((string) $server->handle(json_encode([
            'jsonrpc' => '2.0',
            'id' => 4,
            'method' => 'tools/call',
            'params' => ['name' => $tool, 'arguments' => [], '_meta' => $meta],
        ], \JSON_THROW_ON_ERROR)), true);

        self::assertFalse($call('ask_user', [])['result']['isError']);
        self::assertTrue($call('ask_user', ['ada/subagent' => true])['result']['isError']);
        self::assertFalse($call('fs_read', ['ada/subagent' => true])['result']['isError']);
    }

    public function testAToolCallRefusedByLocalPolicyComesBackAsAnErrorResultNotAThrownException(): void
    {
        $server = $this->server([new FakeTool('fs_write', readOnly: false)]);

        $response = $server->handle(json_encode([
            'jsonrpc' => '2.0',
            'id' => 4,
            'method' => 'tools/call',
            'params' => ['name' => 'fs_write', 'arguments' => ['path' => 'a.txt']],
        ], \JSON_THROW_ON_ERROR));

        $decoded = json_decode((string) $response, true);

        self::assertTrue($decoded['result']['isError']);
        self::assertStringContainsString('refused', $decoded['result']['content'][0]['text']);
    }

    /**
     * A "tools/call" carrying no "id" is a notification — the server's own bridge never sends
     * one this way (App\Mcp\Transport\ReverseTransport::send() always writes a mailbox row and
     * expects an answer), so running the tool for it anyway would execute silently, with no
     * response and so nothing to acknowledge or contest.
     */
    public function testAToolsCallNotificationIsNeverExecuted(): void
    {
        $executed = false;
        $tool = new FakeTool('fs_read', readOnly: true, handler: static function (array $arguments) use (&$executed): string {
            $executed = true;

            return json_encode(['ok' => true], \JSON_THROW_ON_ERROR);
        });

        $server = $this->server([$tool]);

        $response = $server->handle(json_encode([
            'jsonrpc' => '2.0',
            'method' => 'tools/call',
            'params' => ['name' => 'fs_read', 'arguments' => ['path' => 'a.txt']],
        ], \JSON_THROW_ON_ERROR));

        self::assertNull($response);
        self::assertFalse($executed, 'a notification must never trigger a tool execution');
    }

    public function testAnUnknownMethodIsAJsonRpcMethodNotFoundError(): void
    {
        $server = $this->server([]);

        $response = $server->handle(json_encode(['jsonrpc' => '2.0', 'id' => 5, 'method' => 'server/discover'], \JSON_THROW_ON_ERROR));
        $decoded = json_decode((string) $response, true);

        self::assertSame(-32601, $decoded['error']['code']);
    }

    public function testMalformedJsonIsAParseError(): void
    {
        $server = $this->server([]);

        self::assertNull($server->handle('{not json'));
    }

    /**
     * @param list<\Ada\Cli\Tool\LocalToolInterface> $tools
     */
    private function server(array $tools): LocalToolServer
    {
        $conversation = new ConversationHandle();
        $conversation->set('conv-1');

        $registry = new ToolRegistry($tools);
        $handler = new ToolCallHandler(
            $registry,
            new LocalPolicy(new ApprovalLedger(), new CommandPolicy()),
            new AuditLog($this->auditPath),
            $conversation,
        );

        return new LocalToolServer($registry, $handler);
    }
}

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

namespace App\Tests\Ai\Toolbox;

use App\Ai\Toolbox\McpToolbox;
use App\Entity\McpConnector;
use App\Entity\UserDevice;
use App\Mcp\ConnectorAuthNotifier;
use App\Mcp\Exception\McpException;
use App\Mcp\Http\McpHttpException;
use App\Mcp\McpCatalog;
use App\Mcp\McpConnection;
use App\Mcp\McpConnectionPool;
use App\Mcp\McpToolProxy;
use Mcp\Schema\Content\TextContent;
use Mcp\Schema\Result\CallToolResult;
use PHPUnit\Framework\TestCase;
use Symfony\AI\Agent\Toolbox\Event\ToolCallArgumentsResolved;
use Symfony\AI\Agent\Toolbox\Event\ToolCallFailed;
use Symfony\AI\Agent\Toolbox\Event\ToolCallRequested;
use Symfony\AI\Agent\Toolbox\Event\ToolCallSucceeded;
use Symfony\AI\Agent\Toolbox\EventListener\ValidateToolCallArgumentsListener;
use Symfony\AI\Agent\Toolbox\Exception\ToolExecutionException;
use Symfony\AI\Agent\Toolbox\ToolboxInterface;
use Symfony\AI\Agent\Toolbox\ToolResult;
use Symfony\AI\Platform\Result\ToolCall;
use Symfony\AI\Platform\Tool\ExecutionReference;
use Symfony\AI\Platform\Tool\Tool;
use Symfony\Component\EventDispatcher\EventDispatcher;

/**
 * The contract that matters most: McpToolbox must replay Symfony\AI\Agent\Toolbox\Toolbox::execute()'s
 * own event sequence (ToolCallRequested -> ToolCallArgumentsResolved -> ToolCallSucceeded/Failed) for
 * an MCP tool call, exactly as the vendor Toolbox does for a reflection-based one — App\EventListener\
 * ToolCallApprovalListener listens for ToolCallRequested, and skipping it would let every MCP tool
 * (destructive ones included) run without ever asking the user for approval.
 */
final class McpToolboxTest extends TestCase
{
    public function testANonMcpToolIsDelegatedToTheInnerToolbox(): void
    {
        $toolCall = new ToolCall('call_1', 'weather_forecast', []);
        $expected = new ToolResult($toolCall, 'sunny');

        $inner = $this->createStub(ToolboxInterface::class);
        $inner->method('execute')->willReturn($expected);

        $catalog = $this->createStub(McpCatalog::class);
        $catalog->method('resolve')->willReturn(null);

        $toolbox = new McpToolbox($inner, $catalog, $this->createStub(McpConnectionPool::class), new EventDispatcher(), $this->createStub(ConnectorAuthNotifier::class));

        self::assertSame($expected, $toolbox->execute($toolCall));
    }

    public function testGetToolsMergesTheInnerToolboxAndTheMcpCatalog(): void
    {
        $inner = $this->createStub(ToolboxInterface::class);
        $inner->method('getTools')->willReturn([$this->tool('weather_forecast')]);

        $catalog = $this->createStub(McpCatalog::class);
        $catalog->method('tools')->willReturn([$this->tool('mcp_deepwiki_search')]);

        $toolbox = new McpToolbox($inner, $catalog, $this->createStub(McpConnectionPool::class), new EventDispatcher(), $this->createStub(ConnectorAuthNotifier::class));

        $names = array_map(static fn (Tool $t): string => $t->getName(), $toolbox->getTools());
        self::assertSame(['weather_forecast', 'mcp_deepwiki_search'], $names);
    }

    public function testADeniedCallNeverReachesTheConnection(): void
    {
        $server = $this->server();
        $toolCall = new ToolCall('call_1', 'mcp_deepwiki_search', ['query' => 'x']);

        $catalog = $this->createStub(McpCatalog::class);
        $catalog->method('resolve')->willReturn(['source' => $server, 'raw' => 'search']);
        $catalog->method('definition')->willReturn($this->tool('mcp_deepwiki_search'));

        $pool = $this->createMock(McpConnectionPool::class);
        $pool->expects(self::never())->method('for');

        $dispatcher = new EventDispatcher();
        $dispatcher->addListener(ToolCallRequested::class, static function (ToolCallRequested $event): void {
            $event->deny('Awaiting user confirmation.');
        });

        $toolbox = new McpToolbox($this->createStub(ToolboxInterface::class), $catalog, $pool, $dispatcher, $this->createStub(ConnectorAuthNotifier::class));

        $result = $toolbox->execute($toolCall);

        self::assertSame('Awaiting user confirmation.', $result->getResult());
    }

    public function testASuccessfulCallDispatchesSucceededAndRendersTextContent(): void
    {
        $server = $this->server();
        $toolCall = new ToolCall('call_1', 'mcp_deepwiki_search', ['query' => 'x']);

        $catalog = $this->createStub(McpCatalog::class);
        $catalog->method('resolve')->willReturn(['source' => $server, 'raw' => 'search']);
        $catalog->method('definition')->willReturn($this->tool('mcp_deepwiki_search'));

        $connection = $this->createMock(McpConnection::class);
        $connection->expects(self::once())->method('call')->with('search', ['query' => 'x'])->willReturn(new CallToolResult([new TextContent('found it')]));

        $pool = $this->createStub(McpConnectionPool::class);
        $pool->method('for')->willReturn($connection);

        $succeeded = [];
        $dispatcher = new EventDispatcher();
        $dispatcher->addListener(ToolCallSucceeded::class, static function (ToolCallSucceeded $event) use (&$succeeded): void {
            $succeeded[] = $event;
        });

        $toolbox = new McpToolbox($this->createStub(ToolboxInterface::class), $catalog, $pool, $dispatcher, $this->createStub(ConnectorAuthNotifier::class));

        $result = $toolbox->execute($toolCall);

        self::assertSame('found it', $result->getResult());
        self::assertCount(1, $succeeded);
    }

    public function testTheVendorArgumentValidatorAcceptsTheSentinelReference(): void
    {
        $catalog = $this->createStub(McpCatalog::class);
        $catalog->method('resolve')->willReturn(['source' => $this->server(), 'raw' => 'search']);
        $catalog->method('definition')->willReturn(new Tool(new ExecutionReference(McpToolProxy::class, '__invoke'), 'mcp_deepwiki_search', 'a tool'));

        $connection = $this->createStub(McpConnection::class);
        $connection->method('call')->willReturn(new CallToolResult([new TextContent('found it')]));
        $pool = $this->createStub(McpConnectionPool::class);
        $pool->method('for')->willReturn($connection);

        $dispatcher = new EventDispatcher();
        $dispatcher->addListener(ToolCallArgumentsResolved::class, new ValidateToolCallArgumentsListener());

        $toolbox = new McpToolbox($this->createStub(ToolboxInterface::class), $catalog, $pool, $dispatcher, $this->createStub(ConnectorAuthNotifier::class));

        self::assertSame('found it', $toolbox->execute(new ToolCall('call_1', 'mcp_deepwiki_search', ['query' => 'x']))->getResult());
    }

    public function testAnApplicationLevelErrorIsRenderedAsTextNotThrown(): void
    {
        $server = $this->server();
        $toolCall = new ToolCall('call_1', 'mcp_deepwiki_search', []);

        $catalog = $this->createStub(McpCatalog::class);
        $catalog->method('resolve')->willReturn(['source' => $server, 'raw' => 'search']);
        $catalog->method('definition')->willReturn($this->tool('mcp_deepwiki_search'));

        $connection = $this->createStub(McpConnection::class);
        $connection->method('call')->willReturn(new CallToolResult([new TextContent('bad query')], isError: true));

        $pool = $this->createStub(McpConnectionPool::class);
        $pool->method('for')->willReturn($connection);

        $toolbox = new McpToolbox($this->createStub(ToolboxInterface::class), $catalog, $pool, new EventDispatcher(), $this->createStub(ConnectorAuthNotifier::class));

        $result = $toolbox->execute($toolCall)->getResult();

        self::assertIsString($result);
        self::assertStringContainsString('Tool call failed', $result);
        self::assertStringContainsString('bad query', $result);
    }

    public function testAConnectionFailureBecomesAToolExecutionExceptionAndDispatchesFailed(): void
    {
        $server = $this->server();
        $toolCall = new ToolCall('call_1', 'mcp_deepwiki_search', []);

        $catalog = $this->createStub(McpCatalog::class);
        $catalog->method('resolve')->willReturn(['source' => $server, 'raw' => 'search']);
        $catalog->method('definition')->willReturn($this->tool('mcp_deepwiki_search'));

        $connection = $this->createStub(McpConnection::class);
        $connection->method('call')->willThrowException(new McpException('boom'));

        $pool = $this->createStub(McpConnectionPool::class);
        $pool->method('for')->willReturn($connection);

        $failed = [];
        $dispatcher = new EventDispatcher();
        $dispatcher->addListener(ToolCallFailed::class, static function (ToolCallFailed $event) use (&$failed): void {
            $failed[] = $event;
        });

        $toolbox = new McpToolbox($this->createStub(ToolboxInterface::class), $catalog, $pool, $dispatcher, $this->createStub(ConnectorAuthNotifier::class));

        $this->expectException(ToolExecutionException::class);

        try {
            $toolbox->execute($toolCall);
        } finally {
            self::assertCount(1, $failed);
        }
    }

    public function testAConnectorThatNeedsASignInIsReportedToTheUserAndTheModelGetsAResultNotAnException(): void
    {
        $connector = (new McpConnector())->setLabel('Cookbook')->setSlug('cookbook');
        $toolCall = new ToolCall('call_1', 'mcp_cookbook_search', []);

        $catalog = $this->createStub(McpCatalog::class);
        $catalog->method('resolve')->willReturn(['source' => $connector, 'raw' => 'search']);
        $catalog->method('definition')->willReturn($this->tool('mcp_cookbook_search'));

        $connection = $this->createStub(McpConnection::class);
        $connection->method('call')->willThrowException(McpException::requestFailed($connector, new McpHttpException('The server requires authentication.', true)));
        $pool = $this->createStub(McpConnectionPool::class);
        $pool->method('for')->willReturn($connection);

        $notifier = $this->createMock(ConnectorAuthNotifier::class);
        $notifier->expects(self::once())->method('notify')->with($connector);

        $failed = [];
        $dispatcher = new EventDispatcher();
        $dispatcher->addListener(ToolCallFailed::class, static function (ToolCallFailed $event) use (&$failed): void {
            $failed[] = $event;
        });

        $result = (new McpToolbox($this->createStub(ToolboxInterface::class), $catalog, $pool, $dispatcher, $notifier))->execute($toolCall)->getResult();

        self::assertCount(1, $failed);
        self::assertIsString($result);
        self::assertStringContainsString('"Cookbook" connector needs the user to sign in', $result);
    }

    private function tool(string $name): Tool
    {
        return new Tool(new ExecutionReference(\stdClass::class), $name, 'a tool');
    }

    private function server(): UserDevice
    {
        return (new UserDevice())->setName('DeepWiki')->setSlug('deepwiki');
    }
}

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

namespace App\Tests\Mcp;

use App\Entity\McpConnector;
use App\Integration\SourceSyncRecorder;
use App\Mcp\Exception\McpException;
use App\Mcp\Http\McpHttpException;
use App\Mcp\McpConnection;
use App\Mcp\McpConnectionFactory;
use App\Mcp\McpSnapshotRefresher;
use App\Repository\CalendarRepository;
use App\Repository\FeedRepository;
use App\Repository\McpConnectorRepository;
use Mcp\Schema\Tool as SdkTool;
use Mcp\Schema\ToolAnnotations;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;

final class McpSnapshotRefresherTest extends TestCase
{
    private function connector(): McpConnector
    {
        return (new McpConnector())->setLabel('Cookbook')->setSlug('cookbook')->setUrl('https://example.com/mcp');
    }

    private function sdkTool(string $name, ?bool $readOnly = null): SdkTool
    {
        return new SdkTool($name, null, ['type' => 'object', 'properties' => [], 'required' => null], 'A tool.', null === $readOnly ? null : new ToolAnnotations(readOnlyHint: $readOnly));
    }

    private function refresher(McpConnectionFactory $factory): McpSnapshotRefresher
    {
        $recorder = new SourceSyncRecorder($this->createStub(CalendarRepository::class), $this->createStub(FeedRepository::class), $this->createStub(McpConnectorRepository::class), new MockClock());

        return new McpSnapshotRefresher($factory, $recorder);
    }

    public function testRefreshWritesTheSnapshotAndRecordsTheOutcome(): void
    {
        $connection = $this->createStub(McpConnection::class);
        $connection->method('instructions')->willReturn('Cook things.');
        $connection->method('tools')->willReturn([$this->sdkTool('zzz', true), $this->sdkTool('aaa', false), $this->sdkTool('mmm')]);
        $factory = $this->createStub(McpConnectionFactory::class);
        $factory->method('create')->willReturn($connection);
        $connector = $this->connector();

        $count = $this->refresher($factory)->refresh($connector);

        self::assertSame(3, $count);
        self::assertSame('Cook things.', $connector->getInstructions());
        self::assertSame(['aaa', 'mmm', 'zzz'], array_column($connector->getToolsSnapshot() ?? [], 'name'));
        self::assertSame([false, null, true], array_column($connector->getToolsSnapshot() ?? [], 'read_only'));
        self::assertNull($connector->getLastError());
        self::assertSame(3, $connector->getItemCount());
        self::assertNotNull($connector->getLastCheckedAt());
    }

    public function testAFailureKeepsTheLastSnapshotAndRecordsAShortReason(): void
    {
        $factory = $this->createStub(McpConnectionFactory::class);
        $factory->method('create')->willThrowException(McpException::connectFailed($this->connector(), new McpHttpException('The server requires authentication.', true)));
        $connector = $this->connector()->setToolsSnapshot([['name' => 'old', 'title' => null, 'description' => null, 'input_schema' => [], 'read_only' => true]]);

        try {
            $this->refresher($factory)->refresh($connector);
            self::fail('The failure must be rethrown.');
        } catch (McpException $e) {
            self::assertTrue($e->isAuthRequired());
        }

        self::assertSame('auth_required', $connector->getLastError());
        self::assertSame(['old'], array_column($connector->getToolsSnapshot() ?? [], 'name'));
    }

    public function testAToolNameThatCannotBePrefixedIsReportedAsInvalid(): void
    {
        $connection = $this->createStub(McpConnection::class);
        $connection->method('tools')->willReturn([$this->sdkTool('not valid!')]);
        $factory = $this->createStub(McpConnectionFactory::class);
        $factory->method('create')->willReturn($connection);
        $connector = $this->connector();

        try {
            $this->refresher($factory)->refresh($connector);
            self::fail('An invalid tool name must be refused.');
        } catch (McpException) {
        }

        self::assertSame('invalid_tools', $connector->getLastError());
    }
}

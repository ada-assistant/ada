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

namespace App\Tests\MessageHandler;

use App\Message\PurgeExpiredDeviceRpcCalls;
use App\MessageHandler\PurgeExpiredDeviceRpcCallsHandler;
use App\Repository\ChatDeliveryRepository;
use App\Repository\DeviceRpcCallRepository;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * C21: device_rpc_call rows carry request/response payloads that can hold file content read off
 * a user's disk — the daily purge (7-day TTL, MemoryMaintenanceSchedule) is the thing that keeps
 * that table from becoming an unbounded, un-reviewed archive.
 */
final class PurgeExpiredDeviceRpcCallsHandlerTest extends TestCase
{
    private DeviceRpcCallRepository&MockObject $repository;
    private ChatDeliveryRepository&MockObject $deliveries;
    private LoggerInterface&MockObject $logger;
    private PurgeExpiredDeviceRpcCallsHandler $handler;

    protected function setUp(): void
    {
        $this->repository = $this->createMock(DeviceRpcCallRepository::class);
        $this->deliveries = $this->createMock(ChatDeliveryRepository::class);
        $this->logger = $this->createMock(LoggerInterface::class);
        $this->handler = new PurgeExpiredDeviceRpcCallsHandler($this->repository, $this->deliveries, $this->logger);
    }

    public function testDeletesRowsOlderThanSevenDays(): void
    {
        $capturedThreshold = null;

        $this->repository->expects(self::once())
            ->method('deleteOlderThan')
            ->willReturnCallback(static function (\DateTimeImmutable $threshold) use (&$capturedThreshold): int {
                $capturedThreshold = $threshold;

                return 3;
            });

        $this->logger->expects(self::once())->method('info')->with(
            'Purged old device RPC calls.',
            ['count' => 3],
        );

        ($this->handler)(new PurgeExpiredDeviceRpcCalls());

        self::assertNotNull($capturedThreshold);
        $expected = (new \DateTimeImmutable())->modify('-7 days');
        self::assertEqualsWithDelta($expected->getTimestamp(), $capturedThreshold->getTimestamp(), 5);
    }

    public function testLogsNothingWhenNothingWasRemoved(): void
    {
        $this->repository->method('deleteOlderThan')->willReturn(0);

        $this->logger->expects(self::never())->method('info');

        ($this->handler)(new PurgeExpiredDeviceRpcCalls());
    }

    public function testAlsoPurgesChatDeliveriesOlderThanADay(): void
    {
        $this->repository->method('deleteOlderThan')->willReturn(0);

        $threshold = null;
        $this->deliveries->expects(self::once())
            ->method('deleteOlderThan')
            ->willReturnCallback(static function (\DateTimeImmutable $at) use (&$threshold): int {
                $threshold = $at;

                return 0;
            });

        ($this->handler)(new PurgeExpiredDeviceRpcCalls());

        self::assertNotNull($threshold);
        self::assertEqualsWithDelta((new \DateTimeImmutable())->modify('-1 day')->getTimestamp(), $threshold->getTimestamp(), 5);
    }
}

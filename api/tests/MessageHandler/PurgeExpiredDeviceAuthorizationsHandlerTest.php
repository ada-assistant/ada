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

use App\Message\PurgeExpiredDeviceAuthorizations;
use App\MessageHandler\PurgeExpiredDeviceAuthorizationsHandler;
use App\Repository\DeviceAuthorizationRequestRepository;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

#[AllowMockObjectsWithoutExpectations]
final class PurgeExpiredDeviceAuthorizationsHandlerTest extends TestCase
{
    private DeviceAuthorizationRequestRepository&MockObject $repository;
    private LoggerInterface&MockObject $logger;
    private PurgeExpiredDeviceAuthorizationsHandler $handler;

    protected function setUp(): void
    {
        $this->repository = $this->createMock(DeviceAuthorizationRequestRepository::class);
        $this->logger = $this->createMock(LoggerInterface::class);
        $this->handler = new PurgeExpiredDeviceAuthorizationsHandler($this->repository, $this->logger);
    }

    public function testDeletesRequestsExpiredForMoreThanSevenDays(): void
    {
        $threshold = null;
        $this->repository->expects(self::once())
            ->method('deleteExpiredOlderThan')
            ->willReturnCallback(static function (\DateTimeImmutable $at) use (&$threshold): int {
                $threshold = $at;

                return 2;
            });
        $this->logger->expects(self::once())->method('info')->with('Purged expired device authorization requests.', ['count' => 2]);

        ($this->handler)(new PurgeExpiredDeviceAuthorizations());

        self::assertNotNull($threshold);
        self::assertEqualsWithDelta((new \DateTimeImmutable())->modify('-7 days')->getTimestamp(), $threshold->getTimestamp(), 5);
    }

    public function testLogsNothingWhenNothingWasRemoved(): void
    {
        $this->repository->method('deleteExpiredOlderThan')->willReturn(0);
        $this->logger->expects(self::never())->method('info');

        ($this->handler)(new PurgeExpiredDeviceAuthorizations());
    }
}

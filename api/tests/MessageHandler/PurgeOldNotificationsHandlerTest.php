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

use App\Message\PurgeOldNotifications;
use App\MessageHandler\PurgeOldNotificationsHandler;
use App\Repository\NotificationRepository;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

final class PurgeOldNotificationsHandlerTest extends TestCase
{
    public function testDeletesNotificationsOlderThanNinetyDays(): void
    {
        $threshold = null;
        $repository = $this->createMock(NotificationRepository::class);
        $repository->expects(self::once())->method('deleteOlderThan')
            ->willReturnCallback(static function (\DateTimeImmutable $at) use (&$threshold): int {
                $threshold = $at;

                return 2;
            });
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('info')->with('Purged old notifications.', ['count' => 2]);

        (new PurgeOldNotificationsHandler($repository, $logger))(new PurgeOldNotifications());

        self::assertNotNull($threshold);
        self::assertEqualsWithDelta((new \DateTimeImmutable('-90 days'))->getTimestamp(), $threshold->getTimestamp(), 5);
    }

    public function testLogsNothingWhenNothingWasRemoved(): void
    {
        $repository = $this->createStub(NotificationRepository::class);
        $repository->method('deleteOlderThan')->willReturn(0);
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::never())->method('info');

        (new PurgeOldNotificationsHandler($repository, $logger))(new PurgeOldNotifications());
    }
}

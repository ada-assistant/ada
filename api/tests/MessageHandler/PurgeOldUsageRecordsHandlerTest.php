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

use App\Message\PurgeOldUsageRecords;
use App\MessageHandler\PurgeOldUsageRecordsHandler;
use App\Repository\UsageRecordRepository;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\TestWith;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\MockClock;
use Zenstruck\Foundry\Attribute\ResetDatabase;

#[ResetDatabase]
final class PurgeOldUsageRecordsHandlerTest extends KernelTestCase
{
    /**
     * @param list<string> $kept
     */
    #[TestWith([6, ['2026-06-01', '2026-10-15']])]
    // under the floor, three months are still kept
    #[TestWith([0, ['2026-10-15']])]
    public function testWholeMonthsPastTheRetentionAreDropped(int $months, array $kept): void
    {
        $connection = self::getContainer()->get(Connection::class);
        foreach (['2026-05-31', '2026-06-01', '2026-10-15'] as $day) {
            $connection->insert('usage_record', ['day' => $day, 'source' => 'chat', 'tier' => '', 'model' => 'm']);
        }

        (new PurgeOldUsageRecordsHandler(self::getContainer()->get(UsageRecordRepository::class), new MockClock('2026-12-23'), new NullLogger(), $months))(new PurgeOldUsageRecords());

        self::assertSame($kept, $connection->fetchFirstColumn('SELECT day FROM usage_record ORDER BY day'));
    }
}

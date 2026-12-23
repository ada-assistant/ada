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

use App\Message\PurgeOldAuditEvents;
use App\MessageHandler\PurgeOldAuditEventsHandler;
use App\Repository\AuditEventRepository;
use Doctrine\DBAL\Connection;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\MockClock;
use Zenstruck\Foundry\Attribute\ResetDatabase;

#[ResetDatabase]
final class PurgeOldAuditEventsHandlerTest extends KernelTestCase
{
    public function testItRemovesWhatIsOlderThanTheRetention(): void
    {
        $this->insert('2026-01-01 00:00:00');
        $this->insert('2026-03-01 00:00:00');

        $this->purge(365, '2027-02-01');

        self::assertSame(['2026-03-01 00:00:00'], $this->dates());
    }

    public function testARetentionUnderThirtyDaysIsNotObeyed(): void
    {
        $this->insert('2027-01-20 00:00:00');

        $this->purge(1, '2027-02-01');

        self::assertCount(1, $this->dates());
    }

    private function purge(int $days, string $now): void
    {
        (new PurgeOldAuditEventsHandler(self::getContainer()->get(AuditEventRepository::class), new MockClock($now), new NullLogger(), $days))(new PurgeOldAuditEvents());
    }

    private function insert(string $date): void
    {
        $this->connection()->insert('audit_event', ['occurred_at' => $date, 'action' => 'logout', 'outcome' => 'success', 'origin' => 'web']);
    }

    /**
     * @return list<string>
     */
    private function dates(): array
    {
        return $this->connection()->fetchFirstColumn('SELECT occurred_at FROM audit_event ORDER BY id');
    }

    private function connection(): Connection
    {
        return self::getContainer()->get(Connection::class);
    }
}

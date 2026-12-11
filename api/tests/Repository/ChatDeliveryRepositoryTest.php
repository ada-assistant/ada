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

namespace App\Tests\Repository;

use App\Repository\ChatDeliveryRepository;
use DAMA\DoctrineTestBundle\PHPUnit\SkipDatabaseRollback;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Zenstruck\Foundry\Attribute\ResetDatabase;

#[Group('postgres')]
// a second connection is the point of this class: inside DAMA's transaction its writes would wait forever
#[SkipDatabaseRollback]
#[ResetDatabase]
final class ChatDeliveryRepositoryTest extends KernelTestCase
{
    private const int STALE = 2400;

    protected function setUp(): void
    {
        $this->em()->getConnection()->executeStatement('DELETE FROM chat_delivery');
    }

    public function testOnlyTheFirstClaimOfADeliveryWins(): void
    {
        $now = new \DateTimeImmutable();

        self::assertTrue($this->repository()->claim('job-1', $now, self::STALE));
        self::assertFalse($this->repository()->claim('job-1', $now, self::STALE));
        self::assertTrue($this->repository()->claim('job-2', $now, self::STALE));
    }

    public function testAClaimMadeThroughAnotherConnectionIsSeen(): void
    {
        $now = new \DateTimeImmutable();
        $other = DriverManager::getConnection($this->em()->getConnection()->getParams());
        $other->insert('chat_delivery', ['delivery_id' => hash('xxh128', 'job-1'), 'claimed_at' => $now], ['claimed_at' => Types::DATETIME_IMMUTABLE]);

        // the other worker holds the row: the unique key, not any cache, refuses this one
        self::assertFalse($this->repository()->claim('job-1', $now, self::STALE));
    }

    public function testAMarkOlderThanTheStaleDelayIsTakenOver(): void
    {
        $now = new \DateTimeImmutable();
        self::assertTrue($this->repository()->claim('job-1', $now->modify('-3000 seconds'), self::STALE));

        // the id came back for a new message (a restored dump, a recreated queue table)
        self::assertTrue($this->repository()->claim('job-1', $now, self::STALE));
        self::assertFalse($this->repository()->claim('job-1', $now, self::STALE));
    }

    public function testADeliveryStillInsideTheStaleDelayIsNotTakenOver(): void
    {
        $now = new \DateTimeImmutable();
        $this->repository()->claim('job-1', $now->modify('-1300 seconds'), self::STALE);

        // the redelivery timeout (1200s) elapsed and the message was handed out again while the first run goes on
        self::assertFalse($this->repository()->claim('job-1', $now, self::STALE));
    }

    public function testDeleteOlderThanKeepsRecentRows(): void
    {
        $now = new \DateTimeImmutable();
        $this->repository()->claim('old', $now->modify('-2 days'), self::STALE);
        $this->repository()->claim('new', $now, self::STALE);

        self::assertSame(1, $this->repository()->deleteOlderThan($now->modify('-1 day')));
        self::assertFalse($this->repository()->claim('new', $now, self::STALE));
        self::assertTrue($this->repository()->claim('old', $now, self::STALE));
    }

    private function repository(): ChatDeliveryRepository
    {
        return self::getContainer()->get(ChatDeliveryRepository::class);
    }

    private function em(): EntityManagerInterface
    {
        return self::getContainer()->get(EntityManagerInterface::class);
    }
}

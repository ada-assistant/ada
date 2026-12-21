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

namespace App\Tests\Health;

use App\Health\HeartbeatRepository;
use App\Health\HeartbeatRow;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Zenstruck\Foundry\Attribute\ResetDatabase;

#[ResetDatabase]
#[Group('postgres')]
final class HeartbeatRepositoryTest extends KernelTestCase
{
    private function repository(): HeartbeatRepository
    {
        return self::getContainer()->get(HeartbeatRepository::class);
    }

    public function testABeatCreatesTheRowThenMovesIt(): void
    {
        $t0 = new \DateTimeImmutable('2026-12-21 10:00:00');
        $this->repository()->beat('worker:h:chat', $t0);
        $this->repository()->beat('worker:h:chat', $t0->modify('+20 seconds'));

        $rows = $this->repository()->all();

        self::assertCount(1, $rows);
        self::assertEquals($t0->modify('+20 seconds'), $rows[0]->beatAt);
        self::assertNull($rows[0]->busySince);
    }

    public function testBusyThenFree(): void
    {
        $t0 = new \DateTimeImmutable('2026-12-21 10:00:00');
        $this->repository()->markBusy('worker:h:chat', $t0);
        self::assertEquals($t0, $this->repository()->all()[0]->busySince);

        // a beat of the loop keeps the busy mark
        $this->repository()->beat('worker:h:chat', $t0->modify('+30 seconds'));
        self::assertEquals($t0, $this->repository()->all()[0]->busySince);

        $this->repository()->markFree('worker:h:chat', $t0->modify('+40 seconds'));
        self::assertNull($this->repository()->all()[0]->busySince);
    }

    public function testAFailureDateSurvivesTheNextSuccess(): void
    {
        $t0 = new \DateTimeImmutable('2026-12-21 10:00:00');
        $this->repository()->markJob('job:RunDueScheduledTasks', $t0, true);
        $this->repository()->markJob('job:RunDueScheduledTasks', $t0->modify('+1 minute'), false);

        $row = $this->repository()->all()[0];

        self::assertEquals($t0, $row->failedAt);
        self::assertEquals($t0->modify('+1 minute'), $row->beatAt);
    }

    public function testDeleteAndPurge(): void
    {
        $now = new \DateTimeImmutable('2026-12-21 10:00:00');
        $this->repository()->beat('worker:h:a', $now->modify('-2 hours'));
        $this->repository()->beat('worker:h:b', $now);
        $this->repository()->beat('worker:h:c', $now);

        self::assertSame(1, $this->repository()->deleteOlderThan($now->modify('-1 hour')));
        $this->repository()->delete('worker:h:b');

        self::assertSame(['worker:h:c'], array_map(static fn (HeartbeatRow $r): string => $r->name, $this->repository()->all()));
    }

    public function testAliveMeansABeatOrAHandlerThatIsStillWithinItsTimeout(): void
    {
        $now = new \DateTimeImmutable('2026-12-21 10:00:00');

        self::assertTrue((new HeartbeatRow('worker:h:chat', $now->modify('-89 seconds'), null, null))->isAlive($now));
        self::assertFalse((new HeartbeatRow('worker:h:chat', $now->modify('-91 seconds'), null, null))->isAlive($now));
        self::assertTrue((new HeartbeatRow('worker:h:background', $now->modify('-5 minutes'), $now->modify('-5 minutes'), null))->isAlive($now));
        self::assertFalse((new HeartbeatRow('worker:h:background', $now->modify('-30 minutes'), $now->modify('-30 minutes'), null))->isAlive($now));
    }
}

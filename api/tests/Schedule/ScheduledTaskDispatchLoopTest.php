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

namespace App\Tests\Schedule;

use App\Factory\ScheduledTaskFactory;
use App\Repository\ScheduledTaskRepository;
use App\Schedule\ScheduleComputer;
use App\Schedule\ScheduledTaskDispatcher;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;
use Zenstruck\Foundry\Attribute\ResetDatabase;

/**
 * Regression test for the "briefing quotidien" production incident: a recurring task whose
 * stored timezone (here UTC) lags behind the server's (Europe/Paris) fired every minute for
 * the whole gap between the two timezones instead of once a day.
 *
 * ScheduledTask.nextRunAt is a naive (timezone-less) datetime column. Before the fix,
 * ScheduleComputer::nextCronRun() returned the next run computed IN THE TASK'S timezone,
 * which Doctrine then persisted verbatim — while ScheduledTaskRepository::findDue() compares
 * it against a "now" built in the SERVER's timezone. A task stored with UTC digits ("06:30")
 * kept being re-selected by findDue() every minute from 06:30 to 08:30 Paris time (the
 * summer UTC+2 offset), because ScheduledTaskDispatcher::advance() kept recomputing "today
 * 06:30 UTC" until the server-tz "now" finally passed that instant.
 *
 * The fix makes nextCronRun()/parseOneOffRunAt() always return the instant re-expressed in
 * the server's default timezone, so the persisted naive digits stay directly comparable to
 * findDue()'s "now" regardless of the task's own timezone.
 *
 * (advance() is now private to ScheduledTaskDispatcher; the test drives it through
 * dispatchDue(), i.e. the exact production path.)
 */
#[ResetDatabase]
final class ScheduledTaskDispatchLoopTest extends KernelTestCase
{
    private string $previousTimezone;
    private ScheduledTaskRepository $repository;
    private ScheduledTaskDispatcher $dispatcher;

    protected function setUp(): void
    {
        $this->previousTimezone = date_default_timezone_get();
        date_default_timezone_set('Europe/Paris');

        $this->repository = self::getContainer()->get(ScheduledTaskRepository::class);

        $messageBus = $this->createStub(MessageBusInterface::class);
        $messageBus->method('dispatch')->willReturnCallback(static fn (object $m) => new Envelope($m));

        $this->dispatcher = new ScheduledTaskDispatcher(
            $this->repository,
            new ScheduleComputer(),
            self::getContainer()->get(EntityManagerInterface::class),
            $messageBus,
        );
    }

    protected function tearDown(): void
    {
        date_default_timezone_set($this->previousTimezone);

        parent::tearDown();
    }

    public function testTaskWithTimezoneBehindServerIsNotReselectedOnTheNextTick(): void
    {
        // Simulate the exact legacy DB state of the incident: nextRunAt stored with naive
        // "06:30" digits (what the pre-fix ScheduleComputer would have persisted for a task
        // whose timezone is UTC), regardless of which PHP DateTimeZone object carries them —
        // Doctrine's datetime_immutable type only ever persists the wall-clock digits.
        $task = ScheduledTaskFactory::createOne([
            'cronExpression' => '30 6 * * *',
            'runAt' => null,
            'timezone' => 'UTC',
            'nextRunAt' => new \DateTimeImmutable('2026-07-05 06:30:00'),
            'active' => true,
        ]);

        // A tick firing mid-way through the incident's loop window: the task's naive digits
        // ("06:30") already register as due in Paris wall-clock time, but the instant behind
        // "07:00 Paris" (05:00 UTC) is still BEFORE this UTC-anchored cron's next occurrence
        // (06:30 UTC == 08:30 Paris) — this is precisely the 06:30-08:30 Paris window observed
        // in production.
        $now = new \DateTimeImmutable('2026-07-05 07:00:00');
        self::assertCount(1, $this->repository->findDue($now), 'The task must be due once it has passed its stored (naive) run time.');

        $this->dispatcher->dispatchDue($now);

        // The core regression assertion: before the fix, advance() recomputed "today 06:30
        // UTC" without re-expressing it in the server timezone, so the stored digits stayed
        // "06:30" — still <= "07:01" naively — and the task fired again on every following
        // tick until the server-tz "now" finally passed 06:30 UTC (i.e. 08:30 Paris), a
        // two-hour every-minute loop. After the fix, nextRunAt is re-expressed in the server
        // timezone as "08:30" (still today, still in the future), so the task is not
        // reselected one minute later.
        $oneMinuteLater = $now->modify('+1 minute');
        self::assertCount(0, $this->repository->findDue($oneMinuteLater), 'The task must not fire again on the next tick.');

        self::assertSame('2026-07-05 08:30:00', $task->getNextRunAt()?->format('Y-m-d H:i:s'));
    }

    public function testARecurringTaskStopsAfterItsLastDay(): void
    {
        $task = ScheduledTaskFactory::createOne([
            'cronExpression' => '0 9 * * *',
            'runAt' => null,
            'timezone' => 'Europe/Paris',
            'nextRunAt' => new \DateTimeImmutable('2026-07-05 09:00:00'),
            'endsAt' => new \DateTimeImmutable('2026-07-05 23:59:59'),
            'active' => true,
        ]);

        $report = $this->dispatcher->dispatchDue(new \DateTimeImmutable('2026-07-05 09:00:30'));

        // the last occurrence still runs, then the task is paused with nothing left to run
        self::assertCount(1, $report->dispatched);
        self::assertFalse($task->isActive());
        self::assertNull($task->getNextRunAt());
    }

    public function testATaskStillRunsWhenItsNextOccurrenceIsOnTheLastDay(): void
    {
        $task = ScheduledTaskFactory::createOne([
            'cronExpression' => '0 9 * * *',
            'runAt' => null,
            'timezone' => 'Europe/Paris',
            'nextRunAt' => new \DateTimeImmutable('2026-07-04 09:00:00'),
            'endsAt' => new \DateTimeImmutable('2026-07-05 23:59:59'),
            'active' => true,
        ]);

        $this->dispatcher->dispatchDue(new \DateTimeImmutable('2026-07-04 09:00:30'));

        self::assertTrue($task->isActive());
        self::assertSame('2026-07-05 09:00:00', $task->getNextRunAt()?->format('Y-m-d H:i:s'));
    }
}

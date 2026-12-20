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

use App\Schedule\ScheduleComputer;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Scheduler\Trigger\CronExpressionTrigger;

final class ScheduleComputerTest extends TestCase
{
    private ScheduleComputer $computer;

    protected function setUp(): void
    {
        $this->computer = new ScheduleComputer();
    }

    // -------------------------------------------------------------------------
    // assertTimezone
    // -------------------------------------------------------------------------

    public function testAssertTimezoneAcceptsValidIanaName(): void
    {
        $this->computer->assertTimezone('Europe/Paris');
        $this->computer->assertTimezone('America/New_York');
        $this->computer->assertTimezone('UTC');

        $this->addToAssertionCount(3);
    }

    public function testAssertTimezoneThrowsOnInvalidName(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Invalid timezone');

        $this->computer->assertTimezone('Not/A/Timezone');
    }

    // -------------------------------------------------------------------------
    // makeTrigger
    // -------------------------------------------------------------------------

    public function testMakeTriggerAcceptsValidCronExpression(): void
    {
        $trigger = $this->computer->makeTrigger('0 8 * * *', 'UTC');

        $this->assertInstanceOf(CronExpressionTrigger::class, $trigger);
    }

    public function testMakeTriggerThrowsOnInvalidCronExpression(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Invalid cron expression');

        $this->computer->makeTrigger('not-a-cron', 'UTC');
    }

    // -------------------------------------------------------------------------
    // nextCronRun
    // -------------------------------------------------------------------------

    public function testNextCronRunReturnsFutureDate(): void
    {
        $after = new \DateTimeImmutable('2026-01-01 07:59:00', new \DateTimeZone('UTC'));
        $next = $this->computer->nextCronRun('0 8 * * *', 'UTC', $after);

        // Should be 2026-01-01 08:00:00 UTC
        $this->assertGreaterThan($after, $next);
        $this->assertSame('08:00', $next->setTimezone(new \DateTimeZone('UTC'))->format('H:i'));
    }

    public function testNextCronRunsListsConsecutiveOccurrences(): void
    {
        $runs = $this->computer->nextCronRuns('30 7 * * *', 'UTC', new \DateTimeImmutable('2026-10-05 08:00:00 UTC'), 3);

        self::assertSame(
            ['2026-10-06 07:30', '2026-10-07 07:30', '2026-10-08 07:30'],
            array_map(static fn (\DateTimeImmutable $at): string => $at->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i'), $runs),
        );
    }

    public function testNextCronRunsRejectsAnInvalidExpression(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        $this->computer->nextCronRuns('not a cron', 'UTC', new \DateTimeImmutable(), 3);
    }

    public function testNextCronRunIsStrictlyAfterReference(): void
    {
        $after = new \DateTimeImmutable('2026-01-01 08:00:00', new \DateTimeZone('UTC'));
        $next = $this->computer->nextCronRun('0 8 * * *', 'UTC', $after);

        // If $after IS exactly the cron time, the next run must be the following day.
        $this->assertGreaterThan($after, $next);
    }

    public function testNextCronRunRespectsTimezone(): void
    {
        // 0 8 * * * in Europe/Paris — when UTC is 06:59, Paris is 07:59 (winter), next at 08:00 Paris = 07:00 UTC
        $afterUtc = new \DateTimeImmutable('2026-01-01 06:59:00', new \DateTimeZone('UTC'));
        $next = $this->computer->nextCronRun('0 8 * * *', 'Europe/Paris', $afterUtc);

        // Next run in Paris time should be 08:00 Paris = 07:00 UTC (Paris is UTC+1 in winter)
        $nextParis = $next->setTimezone(new \DateTimeZone('Europe/Paris'));
        $this->assertSame('08:00', $nextParis->format('H:i'));
    }

    public function testNextCronRunThrowsOnInvalidCron(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        $this->computer->nextCronRun('bad cron', 'UTC', new \DateTimeImmutable());
    }

    /**
     * Regression test for the "briefing quotidien" production incident: a recurring task
     * whose timezone (here UTC) lags behind the server's (Europe/Paris) must have its
     * nextRunAt re-expressed in the server timezone, otherwise the naive datetime column
     * compares inconsistently against ScheduledTaskRepository::findDue()'s server-tz "now"
     * and the task fires every minute for the whole gap between the two timezones.
     */
    public function testNextCronRunReturnsInstantReExpressedInServerTimezone(): void
    {
        $previousTimezone = date_default_timezone_get();
        date_default_timezone_set('Europe/Paris');

        try {
            // 04:00 UTC == 06:00 Paris (summer, UTC+2).
            $after = new \DateTimeImmutable('2026-07-05 06:00:00', new \DateTimeZone('Europe/Paris'));
            $next = $this->computer->nextCronRun('30 6 * * *', 'UTC', $after);

            // Same instant: 06:30 UTC.
            self::assertSame('2026-07-05 06:30:00', $next->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s'));
            // Re-expressed in the server (Paris) timezone: 08:30, +02:00 in summer — this is
            // what Doctrine's datetime_immutable type persists naively, so it must match the
            // server-tz "now" used by findDue().
            self::assertSame('2026-07-05 08:30:00', $next->format('Y-m-d H:i:s'));
            self::assertSame('+02:00', $next->format('P'));
        } finally {
            date_default_timezone_set($previousTimezone);
        }
    }

    public function testNextCronRunIsNoOpWhenTaskTimezoneEqualsServerTimezone(): void
    {
        $previousTimezone = date_default_timezone_get();
        date_default_timezone_set('Europe/Paris');

        try {
            // A task created through the settings form always stores timezone = server
            // timezone — re-expressing the result must not change the stored digits.
            $after = new \DateTimeImmutable('2026-07-05 06:00:00', new \DateTimeZone('Europe/Paris'));
            $next = $this->computer->nextCronRun('30 6 * * *', 'Europe/Paris', $after);

            self::assertSame('2026-07-05 06:30:00', $next->format('Y-m-d H:i:s'));
        } finally {
            date_default_timezone_set($previousTimezone);
        }
    }

    // -------------------------------------------------------------------------
    // parseOneOffRunAt
    // -------------------------------------------------------------------------

    public function testParseOneOffRunAtInterpretsNaiveDatetimeInGivenTimezone(): void
    {
        // "09:00" without offset must be interpreted as 09:00 Europe/Paris (UTC+2 in summer),
        // which is 07:00 UTC — NOT 09:00 UTC as the old code (no tz argument) would produce.
        $now = new \DateTimeImmutable('2026-06-05 06:00:00', new \DateTimeZone('UTC'));
        $parsed = $this->computer->parseOneOffRunAt('2026-06-05T09:00:00', 'Europe/Paris', $now);

        $this->assertSame('07:00', $parsed->setTimezone(new \DateTimeZone('UTC'))->format('H:i'));
    }

    public function testParseOneOffRunAtIgnoresTimezoneWhenOffsetIsPresent(): void
    {
        // A string with an explicit offset must be honoured; $timezone is irrelevant.
        $now = new \DateTimeImmutable('2026-06-05 00:00:00', new \DateTimeZone('UTC'));
        $parsed = $this->computer->parseOneOffRunAt('2026-06-05T09:00:00+02:00', 'America/New_York', $now);

        $this->assertSame('07:00', $parsed->setTimezone(new \DateTimeZone('UTC'))->format('H:i'));
    }

    public function testParseOneOffRunAtThrowsWhenDatetimeIsInThePast(): void
    {
        $now = new \DateTimeImmutable('2026-06-05 10:00:00', new \DateTimeZone('UTC'));

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('"run_at" datetime must be in the future');

        $this->computer->parseOneOffRunAt('2026-06-05T09:00:00', 'UTC', $now);
    }

    public function testParseOneOffRunAtThrowsOnUnparseable(): void
    {
        $now = new \DateTimeImmutable('2026-01-01');

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Invalid datetime');

        $this->computer->parseOneOffRunAt('not-a-date', 'UTC', $now);
    }

    public function testParseOneOffRunAtReturnsInstantReExpressedInServerTimezone(): void
    {
        $previousTimezone = date_default_timezone_get();
        date_default_timezone_set('Europe/Paris');

        try {
            $now = new \DateTimeImmutable('2026-06-05 06:00:00', new \DateTimeZone('UTC'));
            $parsed = $this->computer->parseOneOffRunAt('2026-06-05T09:00:00', 'UTC', $now);

            // Same instant: 09:00 UTC.
            self::assertSame('2026-06-05 09:00:00', $parsed->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s'));
            // Re-expressed in the server (Paris) timezone: 11:00, +02:00 in summer.
            self::assertSame('2026-06-05 11:00:00', $parsed->format('Y-m-d H:i:s'));
            self::assertSame('+02:00', $parsed->format('P'));
        } finally {
            date_default_timezone_set($previousTimezone);
        }
    }

    public function testAnHourlyCronIsAcceptedAndAFasterOneRefused(): void
    {
        $computer = new ScheduleComputer();
        $now = new \DateTimeImmutable('2026-07-05 07:00:00');

        $computer->assertNotTooFrequent('0 * * * *', 'Europe/Paris', $now);
        $computer->assertNotTooFrequent('0 9 * * 1-5', 'Europe/Paris', $now);

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('more than once an hour');
        $computer->assertNotTooFrequent('*/30 * * * *', 'Europe/Paris', $now);
    }

    public function testAnEndDateIsTheEndOfThatLocalDayAndMustBeInTheFuture(): void
    {
        $computer = new ScheduleComputer();
        $now = new \DateTimeImmutable('2026-07-05 07:00:00');

        $end = $computer->endOfDay('2026-07-06', 'Asia/Tokyo', $now);
        self::assertSame('2026-07-06 23:59:59', $end->setTimezone(new \DateTimeZone('Asia/Tokyo'))->format('Y-m-d H:i:s'));

        $this->expectException(\InvalidArgumentException::class);
        $computer->endOfDay('2026-07-04', 'Asia/Tokyo', $now);
    }
}

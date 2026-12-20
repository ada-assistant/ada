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

namespace App\Schedule;

use Symfony\Component\Scheduler\Trigger\CronExpressionTrigger;

final readonly class ScheduleComputer
{
    /**
     * @throws \InvalidArgumentException when both are null or both are non-null
     */
    public function assertExactlyOneTrigger(?string $cron, ?string $runAt): void
    {
        if (null === $cron && null === $runAt) {
            throw new \InvalidArgumentException('Provide exactly one of "cron" (recurring) or "run_at" (one-off).');
        }
        if (null !== $cron && null !== $runAt) {
            throw new \InvalidArgumentException('Provide "cron" OR "run_at", not both.');
        }
    }

    /**
     * @throws \InvalidArgumentException when the timezone is not recognized
     */
    public function assertTimezone(string $timezone): void
    {
        try {
            new \DateTimeZone($timezone);
        } catch (\Exception) {
            throw new \InvalidArgumentException(\sprintf('Invalid timezone "%s". Use an IANA timezone name (e.g. "Europe/Paris").', $timezone));
        }
    }

    /**
     * @throws \InvalidArgumentException when the cron expression is syntactically invalid
     */
    public function makeTrigger(string $cron, string $timezone): CronExpressionTrigger
    {
        try {
            return CronExpressionTrigger::fromSpec($cron, null, $timezone);
        } catch (\Throwable $e) {
            throw new \InvalidArgumentException(\sprintf('Invalid cron expression "%s": %s', $cron, $e->getMessage()), 0, $e);
        }
    }

    /**
     * Result is re-expressed in the server timezone so it stays comparable to findDue()'s
     * server-tz "now" — else a task whose timezone lags the server's re-fires every tick.
     *
     * @throws \InvalidArgumentException when the cron expression is invalid
     * @throws \RuntimeException         when the trigger cannot compute a next date
     */
    public function nextCronRun(string $cron, string $timezone, \DateTimeImmutable $after): \DateTimeImmutable
    {
        $trigger = $this->makeTrigger($cron, $timezone);
        $next = $trigger->getNextRunDate($after);

        if (null === $next) {
            throw new \RuntimeException(\sprintf('Cron expression "%s" yields no future run date.', $cron));
        }

        return $next->setTimezone(new \DateTimeZone(date_default_timezone_get()));
    }

    /**
     * @return list<\DateTimeImmutable>
     *
     * @throws \InvalidArgumentException when the cron expression is invalid
     * @throws \RuntimeException         when the trigger cannot compute a next date
     */
    public function nextCronRuns(string $cron, string $timezone, \DateTimeImmutable $after, int $count): array
    {
        $runs = [];
        for ($cursor = $after; \count($runs) < $count; $cursor = array_last($runs)) {
            $runs[] = $this->nextCronRun($cron, $timezone, $cursor);
        }

        return $runs;
    }

    /**
     * The occurrences of a cron up to a date, at most $max of them: what a calendar of coming runs
     * needs, bounded so that a frequent cron cannot make an answer of thousands of rows.
     *
     * @return list<\DateTimeImmutable>
     *
     * @throws \InvalidArgumentException when the cron expression is invalid
     */
    public function runsBetween(string $cron, string $timezone, \DateTimeImmutable $after, \DateTimeImmutable $until, int $max): array
    {
        $runs = [];
        $cursor = $after;
        while (\count($runs) < $max) {
            try {
                $cursor = $this->nextCronRun($cron, $timezone, $cursor);
            } catch (\RuntimeException) {
                break;
            }
            if ($cursor > $until) {
                break;
            }
            $runs[] = $cursor;
        }

        return $runs;
    }

    /**
     * Like nextCronRun(), the result is re-expressed in the server timezone to stay comparable
     * to findDue()'s server-tz "now". An offset/"Z" in the string wins over $timezone.
     *
     * @throws \InvalidArgumentException when the string is unparseable or not in the future
     */
    public function parseOneOffRunAt(string $runAt, string $timezone, \DateTimeImmutable $now): \DateTimeImmutable
    {
        try {
            $parsed = new \DateTimeImmutable($runAt, new \DateTimeZone($timezone));
        } catch (\Exception $e) {
            throw new \InvalidArgumentException(\sprintf('Invalid datetime "%s": %s', $runAt, $e->getMessage()), 0, $e);
        }

        if ($parsed <= $now) {
            throw new \InvalidArgumentException('The "run_at" datetime must be in the future.');
        }

        return $parsed->setTimezone(new \DateTimeZone(date_default_timezone_get()));
    }

    /**
     * A cron that fires more than once an hour is refused: the agent sets crons freely, and a
     * mistyped "* * * * *" would otherwise burn the quota until someone notices.
     *
     * @throws \InvalidArgumentException
     */
    public function assertNotTooFrequent(string $cron, string $timezone, \DateTimeImmutable $after): void
    {
        $previous = null;
        foreach ($this->nextCronRuns($cron, $timezone, $after, 24) as $run) {
            if (null !== $previous && $run->getTimestamp() - $previous->getTimestamp() < 3600) {
                throw new \InvalidArgumentException(\sprintf('The cron "%s" runs more than once an hour; the minimum interval is one hour.', $cron));
            }
            $previous = $run;
        }
    }

    /**
     * The last second of a local day, re-expressed in the server timezone like the other dates.
     *
     * @throws \InvalidArgumentException when the date is unparseable or already past
     */
    public function endOfDay(string $date, string $timezone, \DateTimeImmutable $now): \DateTimeImmutable
    {
        try {
            $day = new \DateTimeImmutable($date, new \DateTimeZone($timezone));
        } catch (\Exception $e) {
            throw new \InvalidArgumentException(\sprintf('Invalid date "%s": %s', $date, $e->getMessage()), 0, $e);
        }

        $end = $day->setTime(23, 59, 59);
        if ($end <= $now) {
            throw new \InvalidArgumentException('The "ends_at" date must be in the future.');
        }

        return $end->setTimezone(new \DateTimeZone(date_default_timezone_get()));
    }
}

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

namespace App\Tests\Schedule\Provider;

use App\Schedule\Provider\MemoryMaintenanceSchedule;
use App\Schedule\Provider\ScheduledTaskSchedule;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Scheduler\ScheduleProviderInterface;

/**
 * A schedule that lost its state skips the tick it missed during a restart: the state is a line of
 * scheduler.yaml, pinned here on the schedule the worker really gets.
 */
final class StatefulSchedulesTest extends KernelTestCase
{
    /**
     * @return iterable<string, array{class-string<ScheduleProviderInterface>, int}>
     */
    public static function schedules(): iterable
    {
        yield 'tasks' => [ScheduledTaskSchedule::class, 2];
        yield 'memory' => [MemoryMaintenanceSchedule::class, 10];
    }

    /**
     * @param class-string<ScheduleProviderInterface> $provider
     */
    #[DataProvider('schedules')]
    public function testTheScheduleKeepsItsStateInTheApplicationCache(string $provider, int $messages): void
    {
        $schedule = self::getContainer()->get($provider)->getSchedule();

        self::assertCount($messages, $schedule->getRecurringMessages());
        self::assertSame(self::getContainer()->get('cache.app'), $schedule->getState());
        self::assertNull($schedule->getLock());
    }
}

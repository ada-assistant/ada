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
use PHPUnit\Framework\TestCase;

final class MemoryMaintenanceScheduleTest extends TestCase
{
    public function testSchedulesDailyMaintenanceAndThePurges(): void
    {
        $schedule = new MemoryMaintenanceSchedule()->getSchedule();

        $messages = $schedule->getRecurringMessages();

        $triggers = array_map(static fn ($m): string => (string) $m->getTrigger(), $messages);

        $this->assertCount(14, $messages);
        $this->assertContains('17 * * * *', $triggers);
        $this->assertContains('37 * * * *', $triggers);
        $this->assertContains('0 3 * * *', $triggers);
        $this->assertContains('41 3 * * *', $triggers);
        $this->assertContains('47 3 * * *', $triggers);
        $this->assertContains('53 3 * * *', $triggers);
        $this->assertContains('59 3 * * *', $triggers);
        $this->assertContains('5 4 * * *', $triggers);
        $this->assertContains('11 4 * * *', $triggers);
        $this->assertContains('17 4 * * *', $triggers);
        $this->assertContains('23 4 * * *', $triggers);
        $this->assertContains('29 4 * * *', $triggers);
        $this->assertContains('35 4 * * *', $triggers);
        $this->assertContains('30 4 * * 0', $triggers);
    }

    public function testAScheduledBackupIsAddedWhenTheOperatorSetsOne(): void
    {
        $messages = new MemoryMaintenanceSchedule('0 2 * * *')->getSchedule()->getRecurringMessages();

        $this->assertCount(15, $messages);
        $this->assertContains('0 2 * * *', array_map(static fn ($m): string => (string) $m->getTrigger(), $messages));
    }

    public function testNoBackupIsScheduledByDefault(): void
    {
        $this->assertCount(14, new MemoryMaintenanceSchedule('')->getSchedule()->getRecurringMessages());
    }
}

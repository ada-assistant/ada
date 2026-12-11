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
use Symfony\Contracts\Cache\CacheInterface;

final class MemoryMaintenanceScheduleTest extends TestCase
{
    public function testSchedulesDailyMaintenanceAndThePurges(): void
    {
        $schedule = new MemoryMaintenanceSchedule($this->createStub(CacheInterface::class))->getSchedule();

        $messages = $schedule->getRecurringMessages();

        $triggers = array_map(static fn ($m): string => (string) $m->getTrigger(), $messages);

        $this->assertCount(5, $messages);
        $this->assertContains('17 * * * *', $triggers);
        $this->assertContains('0 3 * * *', $triggers);
        $this->assertContains('41 3 * * *', $triggers);
        $this->assertContains('47 3 * * *', $triggers);
        $this->assertContains('53 3 * * *', $triggers);
    }
}

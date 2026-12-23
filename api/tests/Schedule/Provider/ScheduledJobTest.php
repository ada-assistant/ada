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

use App\Message\ScheduledJob;
use App\Schedule\Provider\MemoryMaintenanceSchedule;
use App\Schedule\Provider\ScheduledTaskSchedule;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Scheduler\Generator\MessageContext;

final class ScheduledJobTest extends TestCase
{
    public function testEveryMessageASchedulerSendsIsRoutedAndRecordedAsAJob(): void
    {
        $recurring = [
            ...new ScheduledTaskSchedule()->getSchedule()->getRecurringMessages(),
            ...new MemoryMaintenanceSchedule('0 2 * * *')->getSchedule()->getRecurringMessages(),
        ];
        $now = new \DateTimeImmutable();

        $sent = 0;
        foreach ($recurring as $message) {
            $context = new MessageContext('test', $message->getId(), $message->getTrigger(), $now);
            foreach ($message->getMessages($context) as $job) {
                ++$sent;
                self::assertInstanceOf(ScheduledJob::class, $job);
            }
        }

        self::assertSame(15, $sent);
    }
}

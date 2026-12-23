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

namespace App\Schedule\Provider;

use App\Message\PollTaskTriggers;
use App\Message\RunDueScheduledTasks;
use Symfony\Component\Scheduler\Attribute\AsSchedule;
use Symfony\Component\Scheduler\RecurringMessage;
use Symfony\Component\Scheduler\Schedule;
use Symfony\Component\Scheduler\ScheduleProviderInterface;

/**
 * Ticks every minute to scan for due scheduled tasks, every five to poll the feed and calendar triggers; consume with `messenger:consume background scheduler_tasks`.
 */
#[AsSchedule('tasks')]
final readonly class ScheduledTaskSchedule implements ScheduleProviderInterface
{
    public function getSchedule(): Schedule
    {
        return (new Schedule())
            ->add(RecurringMessage::every('1 minute', new RunDueScheduledTasks()))
            ->add(RecurringMessage::every('5 minutes', new PollTaskTriggers()));
    }
}

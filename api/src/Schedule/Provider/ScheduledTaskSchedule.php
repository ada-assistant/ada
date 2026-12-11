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
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Scheduler\Attribute\AsSchedule;
use Symfony\Component\Scheduler\RecurringMessage;
use Symfony\Component\Scheduler\Schedule;
use Symfony\Component\Scheduler\ScheduleProviderInterface;
use Symfony\Contracts\Cache\CacheInterface;

/**
 * Ticks every minute to scan for due scheduled tasks, every five to poll the feed and calendar triggers; consume with `messenger:consume async scheduler_tasks`.
 */
#[AsSchedule('tasks')]
final readonly class ScheduledTaskSchedule implements ScheduleProviderInterface
{
    public function __construct(
        #[Autowire(service: 'cache.app')]
        private CacheInterface $cache,
    ) {
    }

    public function getSchedule(): Schedule
    {
        // stateful() persists the last run so a tick missed during a restart is caught up, not skipped
        return (new Schedule())
            ->add(RecurringMessage::every('1 minute', new RunDueScheduledTasks()))
            ->add(RecurringMessage::every('5 minutes', new PollTaskTriggers()))
            ->stateful($this->cache);
    }
}

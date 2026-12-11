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

use App\Message\PurgeExpiredDeviceAuthorizations;
use App\Message\PurgeExpiredDeviceRpcCalls;
use App\Message\PurgeOldNotifications;
use App\Message\PurgeTemporaryConversations;
use App\Message\RunDailyMemoryMaintenance;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Scheduler\Attribute\AsSchedule;
use Symfony\Component\Scheduler\RecurringMessage;
use Symfony\Component\Scheduler\Schedule;
use Symfony\Component\Scheduler\ScheduleProviderInterface;
use Symfony\Contracts\Cache\CacheInterface;

/**
 * Daily memory maintenance; consume with `messenger:consume async scheduler_memory`.
 */
#[AsSchedule('memory')]
final readonly class MemoryMaintenanceSchedule implements ScheduleProviderInterface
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
            ->add(RecurringMessage::cron('0 3 * * *', new RunDailyMemoryMaintenance()))
            ->add(RecurringMessage::cron('41 3 * * *', new PurgeExpiredDeviceAuthorizations()))
            ->add(RecurringMessage::cron('47 3 * * *', new PurgeExpiredDeviceRpcCalls()))
            ->add(RecurringMessage::cron('53 3 * * *', new PurgeOldNotifications()))
            ->add(RecurringMessage::cron('17 * * * *', new PurgeTemporaryConversations()))
            ->stateful($this->cache);
    }
}

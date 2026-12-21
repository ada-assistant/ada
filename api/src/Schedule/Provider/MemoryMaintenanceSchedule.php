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
use App\Message\PurgeMemoryArchive;
use App\Message\PurgeOldNotifications;
use App\Message\PurgeStaleHeartbeats;
use App\Message\PurgeTemporaryConversations;
use App\Message\RunDailyMemoryMaintenance;
use App\Message\RunMemoryDream;
use Symfony\Component\Scheduler\Attribute\AsSchedule;
use Symfony\Component\Scheduler\RecurringMessage;
use Symfony\Component\Scheduler\Schedule;
use Symfony\Component\Scheduler\ScheduleProviderInterface;

/**
 * Daily memory maintenance; consume with `messenger:consume async scheduler_memory`.
 */
#[AsSchedule('memory')]
final readonly class MemoryMaintenanceSchedule implements ScheduleProviderInterface
{
    public function getSchedule(): Schedule
    {
        return (new Schedule())
            ->add(RecurringMessage::cron('0 3 * * *', new RunDailyMemoryMaintenance()))
            ->add(RecurringMessage::cron('41 3 * * *', new PurgeExpiredDeviceAuthorizations()))
            ->add(RecurringMessage::cron('47 3 * * *', new PurgeExpiredDeviceRpcCalls()))
            ->add(RecurringMessage::cron('53 3 * * *', new PurgeOldNotifications()))
            ->add(RecurringMessage::cron('59 3 * * *', new PurgeMemoryArchive()))
            ->add(RecurringMessage::cron('5 4 * * *', new PurgeStaleHeartbeats()))
            ->add(RecurringMessage::cron('30 4 * * 0', new RunMemoryDream()))
            ->add(RecurringMessage::cron('17 * * * *', new PurgeTemporaryConversations()));
    }
}

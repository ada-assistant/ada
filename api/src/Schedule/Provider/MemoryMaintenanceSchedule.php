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
use App\Message\PurgeFailedMessages;
use App\Message\PurgeMemoryArchive;
use App\Message\PurgeOldAuditEvents;
use App\Message\PurgeOldKnownBrowsers;
use App\Message\PurgeOldNotifications;
use App\Message\PurgeOldUsageRecords;
use App\Message\PurgeSpeechCache;
use App\Message\PurgeStaleHeartbeats;
use App\Message\PurgeTemporaryConversations;
use App\Message\PurgeTerminalConversations;
use App\Message\RunBackup;
use App\Message\RunDailyMemoryMaintenance;
use App\Message\RunMemoryDream;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Scheduler\Attribute\AsSchedule;
use Symfony\Component\Scheduler\RecurringMessage;
use Symfony\Component\Scheduler\Schedule;
use Symfony\Component\Scheduler\ScheduleProviderInterface;

/**
 * Daily memory maintenance; consume with `messenger:consume background scheduler_memory`.
 */
#[AsSchedule('memory')]
final readonly class MemoryMaintenanceSchedule implements ScheduleProviderInterface
{
    public function __construct(
        // advanced.backup.schedule of the configuration: empty, no automatic backup
        #[Autowire('%env(ada:ADA_BACKUP_SCHEDULE)%')]
        private string $backupSchedule = '',
    ) {
    }

    public function getSchedule(): Schedule
    {
        $schedule = (new Schedule())
            ->add(RecurringMessage::cron('0 3 * * *', new RunDailyMemoryMaintenance()))
            ->add(RecurringMessage::cron('41 3 * * *', new PurgeExpiredDeviceAuthorizations()))
            ->add(RecurringMessage::cron('47 3 * * *', new PurgeExpiredDeviceRpcCalls()))
            ->add(RecurringMessage::cron('53 3 * * *', new PurgeOldNotifications()))
            ->add(RecurringMessage::cron('59 3 * * *', new PurgeMemoryArchive()))
            ->add(RecurringMessage::cron('5 4 * * *', new PurgeStaleHeartbeats()))
            ->add(RecurringMessage::cron('11 4 * * *', new PurgeOldAuditEvents()))
            ->add(RecurringMessage::cron('17 4 * * *', new PurgeOldKnownBrowsers()))
            ->add(RecurringMessage::cron('23 4 * * *', new PurgeOldUsageRecords()))
            ->add(RecurringMessage::cron('29 4 * * *', new PurgeFailedMessages()))
            ->add(RecurringMessage::cron('35 4 * * *', new PurgeTerminalConversations()))
            ->add(RecurringMessage::cron('30 4 * * 0', new RunMemoryDream()))
            ->add(RecurringMessage::cron('17 * * * *', new PurgeTemporaryConversations()))
            ->add(RecurringMessage::cron('37 * * * *', new PurgeSpeechCache()));

        if ('' !== $this->backupSchedule) {
            $schedule->add(RecurringMessage::cron($this->backupSchedule, new RunBackup()));
        }

        return $schedule;
    }
}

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

namespace App\Messenger;

use App\Message\GenerateConversationTitle;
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
use App\Message\RefreshMemoryTheme;
use App\Message\RunBackup;
use App\Message\RunDailyMemoryMaintenance;
use App\Message\RunMemoryDream;
use Symfony\Component\Mailer\Messenger\SendEmailMessage;

/**
 * Which failed messages an administrator may send again. A closed list: what is not on it can only be deleted.
 *
 * A chat turn or a scheduled run would answer hours later, in a conversation that moved on and on its
 * owner's quota: it is for its owner to ask again. What a messaging app said belongs to the state of a
 * thread at that instant, and the next tick of the scheduler does what a missed tick did not.
 */
final class FailedMessagePolicy
{
    private const array REPLAYABLE = [
        SendEmailMessage::class,
        GenerateConversationTitle::class,
        RunDailyMemoryMaintenance::class,
        RefreshMemoryTheme::class,
        RunMemoryDream::class,
        RunBackup::class,
        PurgeExpiredDeviceAuthorizations::class,
        PurgeExpiredDeviceRpcCalls::class,
        PurgeFailedMessages::class,
        PurgeMemoryArchive::class,
        PurgeOldAuditEvents::class,
        PurgeOldKnownBrowsers::class,
        PurgeOldNotifications::class,
        PurgeOldUsageRecords::class,
        PurgeSpeechCache::class,
        PurgeStaleHeartbeats::class,
        PurgeTemporaryConversations::class,
        PurgeTerminalConversations::class,
    ];

    public static function isReplayable(object $message): bool
    {
        return \in_array($message::class, self::REPLAYABLE, true);
    }
}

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

namespace App\Backup;

/**
 * Every table is either data (kept by a backup) or state in flight (kept as a schema, emptied): a session, a queued
 * message or a lock has nothing to do in an archive, and replaying a queue that is days old would start turns and
 * tasks of another time. TableClassificationTest makes a new table choose.
 */
final class TableClassification
{
    /** what is not worth restoring: after a restoration everyone signs in again, and the queue starts empty */
    public const array IN_FLIGHT = [
        'sessions',
        'rememberme_token',
        'web_session',
        'messenger_messages',
        'chat_delivery',
        'lock_keys',
        'device_rpc_call',
        'device_authorization_request',
        'reset_password_request',
        // the heartbeats of the workers
        'heartbeat',
    ];

    public static function isInFlight(string $table): bool
    {
        return \in_array($table, self::IN_FLIGHT, true);
    }
}

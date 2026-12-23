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

namespace App\Message;

/**
 * Drops the usage history older than "advanced.usage.retention_months".
 */
final readonly class PurgeOldUsageRecords implements ScheduledJob
{
}

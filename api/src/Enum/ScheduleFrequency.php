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

namespace App\Enum;

// ui-only: not persisted; the form mapper translates these into cronExpression / runAt
enum ScheduleFrequency: string
{
    case ONCE = 'once';
    case HOURLY = 'hourly';
    case DAILY = 'daily';
    case WEEKLY = 'weekly';
    case MONTHLY = 'monthly';
    // a cron the form cannot express: kept as it is, never rewritten
    case CUSTOM = 'custom';
}

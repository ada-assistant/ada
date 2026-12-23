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

enum NotificationKind: string
{
    case TASK_RESULT = 'task_result';
    case TASK_FAILURE = 'task_failure';
    case AGENT_NOTICE = 'agent_notice';
    case SYSTEM = 'system';
    case SECURITY = 'security';
}

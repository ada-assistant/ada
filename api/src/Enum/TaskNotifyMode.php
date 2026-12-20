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

// when a finished run reaches the user: every time, or only when the task found something to say
enum TaskNotifyMode: string
{
    case ALWAYS = 'always';
    case WHEN_RELEVANT = 'when_relevant';
}

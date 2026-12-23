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

enum UsageSource: string
{
    case CHAT = 'chat';
    case SCHEDULED = 'scheduled';
    case SUBTASK = 'subtask';
    case MEDIA = 'media';
    // titles and memory maintenance: counted for the instance, billed to nobody
    case UTILITY = 'utility';
}

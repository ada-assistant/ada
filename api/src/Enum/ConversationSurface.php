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

enum ConversationSurface: string
{
    case WEB = 'web';
    case CLI = 'cli';
    // a messaging app: the owner's own assistant in a direct message, or a thread several people write in
    case DIRECT = 'direct';
    case SHARED = 'shared';
}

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

enum ConversationBulkAction: string
{
    case ARCHIVE = 'archive';
    case UNARCHIVE = 'unarchive';
    case DELETE = 'delete';
    case MOVE = 'move';
}

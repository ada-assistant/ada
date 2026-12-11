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

enum NotificationEmailPreference: string
{
    case NEVER = 'never';
    case FALLBACK = 'fallback';
    case ALWAYS = 'always';
}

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

/** how a browser session was opened */
enum WebSessionMethod: string
{
    case PASSWORD = 'password';
    case PASSKEY = 'passkey';
    case SSO = 'sso';
    case REMEMBER_ME = 'remember_me';
}

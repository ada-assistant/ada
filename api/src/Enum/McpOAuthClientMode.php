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

enum McpOAuthClientMode: string
{
    // registered with the authorization server on first connection (RFC 7591)
    case DYNAMIC = 'dynamic';
    // a client_id (and optionally a secret) the user registered themselves
    case MANUAL = 'manual';
}

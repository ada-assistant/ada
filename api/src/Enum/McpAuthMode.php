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

/** how a connector authenticates, as offered when the user adds it (OAuth now / when needed / none) */
enum McpAuthMode: string
{
    case OAUTH_NOW = 'oauth_now';
    case OAUTH_ON_DEMAND = 'oauth_on_demand';
    case NONE = 'none';

    public function usesOAuth(): bool
    {
        return self::NONE !== $this;
    }
}

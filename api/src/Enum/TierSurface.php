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

use App\Entity\Conversation;

/**
 * Where an agent tier can be offered (the configuration "agents.<name>.surfaces"). Coarser than
 * ConversationSurface: WEB is everything that is not the terminal app.
 */
enum TierSurface: string
{
    case WEB = 'web';
    case CLI = 'cli';

    public static function of(Conversation $conversation): self
    {
        return ConversationSurface::CLI === $conversation->getSurface() ? self::CLI : self::WEB;
    }
}

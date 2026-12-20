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

use App\Entity\User;

/**
 * What a person can switch off for their own assistant (profile → Assistant).
 */
enum UserCapability: string
{
    case MEMORY_GENERATION = 'memory_generation';
    case WEB_ACCESS = 'web_access';
    case CONVERSATION_SEARCH = 'conversation_search';

    public function isEnabledFor(User $user): bool
    {
        return match ($this) {
            self::MEMORY_GENERATION => $user->isMemoryGenerationEnabled(),
            self::WEB_ACCESS => $user->isWebAccessEnabled(),
            self::CONVERSATION_SEARCH => $user->isConversationSearchEnabled(),
        };
    }
}

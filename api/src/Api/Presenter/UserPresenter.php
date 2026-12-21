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

namespace App\Api\Presenter;

use App\Api\Resource\UserResource;
use App\Entity\User;

final class UserPresenter
{
    public function present(User $user): UserResource
    {
        return new UserResource(
            $user->getId(),
            $user->getEmail(),
            $user->getFirstName(),
            $user->getLastName(),
            $user->getFullName(),
            $user->getLocale(),
            $user->getTheme()->value,
            $user->getDefaultTier(),
            $user->getTimezone(),
            $user->getNotificationEmail()->value,
            $user->getPasswordChangedAt()?->format(\DATE_ATOM),
            $user->getInstructions(),
            $user->hasPassword(),
            $user->isMemoryGenerationEnabled(),
            $user->isWebAccessEnabled(),
            $user->isConversationSearchEnabled(),
            $user->isAdmin(),
        );
    }
}

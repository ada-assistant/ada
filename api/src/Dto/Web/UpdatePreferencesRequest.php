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

namespace App\Dto\Web;

use App\Enum\NotificationEmailPreference;
use App\Enum\ThemePreference;
use Symfony\Component\Serializer\Attribute\SerializedName;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * Payload of `PATCH /api/web/me/preferences`: `null` (or a key left out) leaves a field unchanged,
 * an empty `locale` / `default_tier` / `timezone` / `instructions` resets it to "no preference".
 */
final readonly class UpdatePreferencesRequest
{
    public function __construct(
        public ?ThemePreference $theme = null,
        public ?string $locale = null,
        #[SerializedName('default_tier')]
        public ?string $defaultTier = null,
        public ?string $timezone = null,
        #[SerializedName('notification_email')]
        public ?NotificationEmailPreference $notificationEmail = null,
        #[Assert\Length(max: 2000)]
        public ?string $instructions = null,
        #[SerializedName('memory_generation')]
        public ?bool $memoryGeneration = null,
        #[SerializedName('web_access')]
        public ?bool $webAccess = null,
        #[SerializedName('conversation_search')]
        public ?bool $conversationSearch = null,
    ) {
    }
}

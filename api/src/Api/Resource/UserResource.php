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

namespace App\Api\Resource;

use Symfony\Component\Serializer\Attribute\SerializedName;

final readonly class UserResource
{
    public function __construct(
        public ?int $id,
        public ?string $email,
        #[SerializedName('first_name')]
        public ?string $firstName,
        #[SerializedName('last_name')]
        public ?string $lastName,
        public string $name,
        public ?string $locale,
        public string $theme,
        #[SerializedName('default_tier')]
        public ?string $defaultTier,
        public ?string $timezone,
        #[SerializedName('notification_email')]
        public string $notificationEmail,
        #[SerializedName('password_changed_at')]
        public ?string $passwordChangedAt = null,
        public ?string $instructions = null,
        #[SerializedName('has_password')]
        public bool $hasPassword = true,
        #[SerializedName('memory_generation')]
        public bool $memoryGeneration = true,
        #[SerializedName('web_access')]
        public bool $webAccess = true,
        #[SerializedName('conversation_search')]
        public bool $conversationSearch = true,
        #[SerializedName('is_admin')]
        public bool $isAdmin = false,
    ) {
    }
}

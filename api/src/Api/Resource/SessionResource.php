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

final readonly class SessionResource
{
    public function __construct(
        public UserResource $user,
        #[SerializedName('passkey_prompt_eligible')]
        public bool $passkeyPromptEligible,
        public MercureResource $mercure,
        public UploadLimitsResource $uploads,
        #[SerializedName('notifications_unread')]
        public int $notificationsUnread,
        #[SerializedName('badge_count')]
        public int $badgeCount,
        #[SerializedName('sign_in_methods')]
        public SignInMethodsResource $signInMethods,
        public VoiceFeaturesResource $features,
        #[SerializedName('vapid_public_key')]
        public ?string $vapidPublicKey = null,
    ) {
    }
}

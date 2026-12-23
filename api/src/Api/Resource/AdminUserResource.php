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

/**
 * An account as an administrator sees it: who it is, whether it can sign in, what it may spend.
 * Nothing the account holds (conversations, memory, connectors) ever appears here.
 */
final readonly class AdminUserResource
{
    public function __construct(
        public int $id,
        public string $email,
        #[SerializedName('first_name')]
        public ?string $firstName,
        #[SerializedName('last_name')]
        public ?string $lastName,
        public string $name,
        #[SerializedName('is_admin')]
        public bool $isAdmin,
        #[SerializedName('is_blocked')]
        public bool $isBlocked,
        #[SerializedName('created_at')]
        public ?string $createdAt,
        #[SerializedName('last_seen_at')]
        public ?string $lastSeenAt,
        #[SerializedName('input_quota')]
        public int $inputQuota,
        #[SerializedName('output_quota')]
        public int $outputQuota,
        #[SerializedName('input_used')]
        public int $inputUsed,
        #[SerializedName('output_used')]
        public int $outputUsed,
        // only on a single account: the list does not need it
        #[SerializedName('sign_in')]
        public ?AdminUserSignInResource $signIn = null,
    ) {
    }
}

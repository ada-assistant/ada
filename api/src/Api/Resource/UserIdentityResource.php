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

final readonly class UserIdentityResource
{
    public function __construct(
        public int $id,
        public string $provider,
        // the provider's label, or its id once it is gone from the configuration
        #[SerializedName('provider_label')]
        public string $providerLabel,
        public ?string $email,
        #[SerializedName('created_at')]
        public ?string $createdAt,
        #[SerializedName('last_used_at')]
        public ?string $lastUsedAt,
    ) {
    }
}

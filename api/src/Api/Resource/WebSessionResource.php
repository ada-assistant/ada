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
 * A browser signed in to the account. The address is truncated to its network.
 */
final readonly class WebSessionResource
{
    public function __construct(
        public int $id,
        public ?string $browser,
        public ?string $os,
        public ?string $ip,
        // `password`, `passkey`, `sso` or `remember_me`
        public string $method,
        #[SerializedName('created_at')]
        public string $createdAt,
        #[SerializedName('last_seen_at')]
        public string $lastSeenAt,
        // the session this request was made from
        public bool $current,
    ) {
    }
}

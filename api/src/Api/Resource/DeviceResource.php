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
 * A linked CLI device. Its token is never returned: only its hash is stored.
 */
final readonly class DeviceResource
{
    public function __construct(
        public ?int $id,
        #[SerializedName('public_id')]
        public string $publicId,
        public string $name,
        public string $slug,
        public string $platform,
        #[SerializedName('cli_version')]
        public ?string $cliVersion,
        #[SerializedName('last_seen_at')]
        public ?string $lastSeenAt,
        #[SerializedName('last_ip')]
        public ?string $lastIp,
        #[SerializedName('revoked_at')]
        public ?string $revokedAt,
        #[SerializedName('created_at')]
        public ?string $createdAt,
        // `read_only` or `always_ask`: whether a read still asks the human
        public string $trust,
        // the device's files may reach a model the administrator marked public
        #[SerializedName('allow_public_tiers')]
        public bool $allowPublicTiers,
    ) {
    }
}

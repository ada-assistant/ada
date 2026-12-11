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
 * What the user is asked to confirm: the terminal that is waiting for approval.
 */
final readonly class DeviceVerificationResource
{
    public function __construct(
        public ?int $id,
        #[SerializedName('device_name')]
        public string $deviceName,
        public string $platform,
        #[SerializedName('cli_version')]
        public ?string $cliVersion,
        public ?string $ip,
        #[SerializedName('created_at')]
        public ?string $createdAt,
        #[SerializedName('expires_at')]
        public ?string $expiresAt,
    ) {
    }
}

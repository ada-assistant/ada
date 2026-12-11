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

namespace App\Api\Resource\Cli;

use Symfony\Component\Serializer\Attribute\SerializedName;

final readonly class CliDeviceCodeResource
{
    public function __construct(
        #[SerializedName('device_code')]
        public string $deviceCode,
        #[SerializedName('user_code')]
        public string $userCode,
        #[SerializedName('verification_uri')]
        public string $verificationUri,
        #[SerializedName('verification_uri_complete')]
        public string $verificationUriComplete,
        #[SerializedName('expires_in')]
        public int $expiresIn,
        public int $interval,
    ) {
    }
}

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

namespace App\Dto;

use Symfony\Component\Serializer\Attribute\SerializedName;
use Symfony\Component\Validator\Constraints as Assert;

final readonly class DeviceTokenRequest
{
    public function __construct(
        #[Assert\NotBlank]
        #[Assert\EqualTo('urn:ietf:params:oauth:grant-type:device_code')]
        #[SerializedName('grant_type')]
        public string $grantType,
        #[Assert\NotBlank]
        #[SerializedName('device_code')]
        public string $deviceCode,
    ) {
    }
}

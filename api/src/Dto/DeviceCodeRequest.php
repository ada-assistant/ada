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

// snake_case wire format, RFC 8628-adjacent — every /api/cli/device/* payload follows it
final readonly class DeviceCodeRequest
{
    public function __construct(
        #[Assert\NotBlank]
        #[Assert\Length(max: 100)]
        #[SerializedName('device_name')]
        public string $deviceName,
        #[Assert\NotBlank]
        #[Assert\Length(max: 30)]
        public string $platform,
        #[Assert\Length(max: 20)]
        #[SerializedName('cli_version')]
        public ?string $cliVersion = null,
    ) {
    }
}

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

final readonly class TotpStatusResource
{
    public function __construct(
        public bool $enabled,
        #[SerializedName('enabled_at')]
        public ?string $enabledAt,
        #[SerializedName('recovery_codes_left')]
        public int $recoveryCodesLeft,
    ) {
    }
}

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

final readonly class UsageResource
{
    public function __construct(
        #[SerializedName('input_used')]
        public int $inputUsed,
        #[SerializedName('input_quota')]
        public int $inputQuota,
        #[SerializedName('output_used')]
        public int $outputUsed,
        #[SerializedName('output_quota')]
        public int $outputQuota,
        #[SerializedName('is_exhausted')]
        public bool $isExhausted,
        #[SerializedName('reset_date')]
        public string $resetDate,
    ) {
    }
}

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
 * What a message may carry, so the composer can refuse a file before sending it; the server checks again.
 */
final readonly class UploadLimitsResource
{
    public function __construct(
        #[SerializedName('max_file_bytes')]
        public int $maxFileBytes,
        #[SerializedName('max_files')]
        public int $maxFiles,
        #[SerializedName('max_total_bytes')]
        public int $maxTotalBytes,
    ) {
    }
}

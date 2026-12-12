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

final readonly class MemoryArchiveResource
{
    public function __construct(
        public int $id,
        public string $content,
        public string $privacy,
        // duplicate | merged | superseded
        public string $reason,
        // the fact that took its place, to show why this one left
        #[SerializedName('replaced_by')]
        public ?string $replacedBy,
        #[SerializedName('archived_at')]
        public string $archivedAt,
    ) {
    }
}

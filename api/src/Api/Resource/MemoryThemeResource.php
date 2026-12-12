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

final readonly class MemoryThemeResource
{
    /**
     * @param list<MemoryFactResource> $facts
     */
    public function __construct(
        public ?int $id,
        public string $name,
        public ?string $summary,
        #[SerializedName('updated_at')]
        public ?string $updatedAt,
        #[SerializedName('catch_all')]
        public bool $catchAll,
        // the recurring subject this theme was born from ("Seat Ateca"), null for a broad theme
        public ?string $subject,
        public array $facts,
        // facts the machine merged away and the owner may still restore
        #[SerializedName('archived_count')]
        public int $archivedCount = 0,
    ) {
    }
}

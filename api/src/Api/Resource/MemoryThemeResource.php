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
        // the theme written as prose, from its facts: absent while it is out of date, never half-fresh
        public ?string $synthesis = null,
        // what a model that may read only public facts is given in its place
        #[SerializedName('public_synthesis')]
        public ?string $publicSynthesis = null,
        // true while a theme with facts has no up-to-date note: it is being written again
        #[SerializedName('synthesis_stale')]
        public bool $synthesisStale = false,
        #[SerializedName('synthesis_updated_at')]
        public ?string $synthesisUpdatedAt = null,
        #[SerializedName('public_summary')]
        public ?string $publicSummary = null,
    ) {
    }
}

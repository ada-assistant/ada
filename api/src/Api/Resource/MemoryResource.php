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

final readonly class MemoryResource
{
    /**
     * @param list<MemoryThemeResource>     $themes
     * @param list<OnboardingTopicResource> $topics
     */
    public function __construct(
        public array $themes,
        // raw souvenirs the nightly pass has not filed yet: a headcount, never listed
        #[SerializedName('inbox_count')]
        public int $inboxCount,
        // the level internal upkeep (titles, folds, extraction, consolidation) always runs at
        #[SerializedName('utility_privacy')]
        public string $utilityPrivacy,
        public array $topics,
    ) {
    }
}

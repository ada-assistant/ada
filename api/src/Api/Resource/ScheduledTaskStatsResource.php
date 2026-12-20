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

/** finished runs only: a run still in progress is neither a success nor a failure yet */
final readonly class ScheduledTaskStatsResource
{
    public function __construct(
        #[SerializedName('run_count')]
        public int $runCount,
        #[SerializedName('success_count')]
        public int $successCount,
        // runs that found nothing to say since the last result delivered, and when the first one ran
        #[SerializedName('silent_streak')]
        public int $silentStreak = 0,
        #[SerializedName('silent_since')]
        public ?string $silentSince = null,
    ) {
    }
}

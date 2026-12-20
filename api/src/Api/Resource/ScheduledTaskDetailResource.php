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

final readonly class ScheduledTaskDetailResource
{
    /**
     * @param list<string>             $upcomingRunAt the next three occurrences (ISO 8601); empty when the task is inactive
     * @param list<SourceReadResource> $sourcesRead
     */
    public function __construct(
        public ScheduledTaskResource $task,
        // the latest finished run with its bubble; null until one ended
        #[SerializedName('latest_result')]
        public ?ScheduledTaskRunDetailResource $latestResult,
        public ScheduledTaskStatsResource $stats,
        #[SerializedName('upcoming_run_at')]
        public array $upcomingRunAt,
        #[SerializedName('schedule_label')]
        public string $scheduleLabel,
        #[SerializedName('sources_read')]
        public array $sourcesRead,
        // the one feed or calendar a trigger watches; null for "all of them", another trigger, or a deleted source
        #[SerializedName('trigger_source')]
        public ?SourceReadResource $triggerSource = null,
        // what the task wrote for its next run; null when it has no notebook or it is empty
        public ?ScheduledTaskNoteResource $note = null,
    ) {
    }
}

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
 * What is due in the coming days: the clock tasks' occurrences in order, then the tasks that start on an event.
 */
final readonly class ScheduledTaskUpcomingResource
{
    /**
     * @param list<UpcomingOccurrenceResource> $occurrences soonest first
     * @param list<UpcomingEventTaskResource>  $eventTasks  active tasks with no predictable time
     */
    public function __construct(
        public array $occurrences,
        #[SerializedName('event_tasks')]
        public array $eventTasks,
    ) {
    }
}

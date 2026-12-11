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
 * A calendar and what Ada sees in it right now (read live): this week's events, capped at 50.
 * Only the tail of the secret URL is ever returned.
 */
final readonly class CalendarDetailResource
{
    /**
     * @param list<CalendarEventResource> $events
     * @param list<UsedByResource>        $usedBy
     */
    public function __construct(
        public CalendarResource $calendar,
        public array $events,
        #[SerializedName('upcoming_count')]
        public int $upcomingCount,
        #[SerializedName('url_tail')]
        public ?string $urlTail,
        #[SerializedName('used_by')]
        public array $usedBy,
    ) {
    }
}

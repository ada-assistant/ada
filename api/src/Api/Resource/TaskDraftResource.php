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
 * The fields of the task form as a draft proposes them: every one optional, none saved.
 */
final readonly class TaskDraftResource
{
    /**
     * @param list<int>|null    $weekdays
     * @param list<string>|null $keywords
     */
    public function __construct(
        public ?string $title = null,
        public ?string $description = null,
        public ?string $prompt = null,
        public ?string $trigger = null,
        public ?string $frequency = null,
        public ?string $time = null,
        public ?array $weekdays = null,
        #[SerializedName('interval_hours')]
        public ?int $intervalHours = null,
        public ?int $minute = null,
        #[SerializedName('day_of_month')]
        public ?string $dayOfMonth = null,
        #[SerializedName('once_at')]
        public ?string $onceAt = null,
        #[SerializedName('ends_on')]
        public ?string $endsOn = null,
        #[SerializedName('feed_id')]
        public ?int $feedId = null,
        #[SerializedName('calendar_id')]
        public ?int $calendarId = null,
        #[SerializedName('minutes_before')]
        public ?int $minutesBefore = null,
        public ?array $keywords = null,
        public ?string $notify = null,
        public ?bool $remember = null,
        public ?string $model = null,
        public ?string $reasoning = null,
    ) {
    }
}

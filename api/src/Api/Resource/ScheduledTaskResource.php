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
 * A task as the form edits it (`frequency`/`time`/`weekdays`/`once_at`, clamped to what the form can edit)
 * plus its scheduling state. `trigger` says what starts it; the schedule fields only mean something
 * for `schedule`. The webhook URL itself is never here: it is answered once, when generated.
 */
final readonly class ScheduledTaskResource
{
    public function __construct(
        public ?int $id,
        public string $title,
        public string $description,
        public string $prompt,
        public string $model,
        public ?string $reasoning,
        public string $frequency,
        #[SerializedName('once_at')]
        public ?string $onceAt,
        public ?string $time,
        /** @var list<int> */
        public array $weekdays,
        #[SerializedName('interval_hours')]
        public ?int $intervalHours,
        public ?int $minute,
        #[SerializedName('day_of_month')]
        public ?string $dayOfMonth,
        public string $timezone,
        #[SerializedName('ends_on')]
        public ?string $endsOn,
        // the schedule in a sentence, in the owner's language
        #[SerializedName('schedule_label')]
        public string $scheduleLabel,
        // when a finished run reaches the user: always, or when_relevant
        public string $notify,
        // whether a run is given the last result and the notebook
        public bool $remember,
        public bool $active,
        #[SerializedName('next_run_at')]
        public ?string $nextRunAt,
        #[SerializedName('last_run_at')]
        public ?string $lastRunAt,
        #[SerializedName('conversation_uuid')]
        public ?string $conversationUuid,
        #[SerializedName('created_at')]
        public string $createdAt,
        public string $trigger,
        #[SerializedName('feed_id')]
        public ?int $feedId,
        #[SerializedName('calendar_id')]
        public ?int $calendarId,
        #[SerializedName('minutes_before')]
        public ?int $minutesBefore,
        /** @var list<string> */
        public array $keywords,
        #[SerializedName('has_webhook_token')]
        public bool $hasWebhookToken,
        #[SerializedName('latest_run')]
        public ?ScheduledTaskRunResource $latestRun = null,
        // the run in progress, if any: where a page starts from before the realtime events take over
        #[SerializedName('running_run_id')]
        public ?int $runningRunId = null,
    ) {
    }
}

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

namespace App\Dto\Web;

use App\Enum\ScheduleFrequency;
use App\Enum\TaskNotifyMode;
use App\Enum\TaskTrigger;
use App\Schedule\ScheduledTaskFormMapper;
use App\Schedule\ScheduledTaskFormModel;
use App\Schedule\Trigger\CalendarTrigger;
use App\Schedule\Trigger\TriggerKeywords;
use Symfony\Component\Serializer\Attribute\SerializedName;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\GroupSequenceProviderInterface;

/**
 * Payload of `POST /api/web/scheduled-tasks` and `PUT /api/web/scheduled-tasks/{id}` (a full
 * replacement). Same rules as App\Schedule\ScheduledTaskFormModel: the groups that depend on the
 * trigger, then on the frequency of a clock one, are selected through the sequence provider.
 */
#[Assert\GroupSequenceProvider]
final readonly class ScheduledTaskRequest implements GroupSequenceProviderInterface
{
    public function __construct(
        #[Assert\NotBlank(normalizer: 'trim')]
        #[Assert\Length(max: 255)]
        public string $title,
        #[Assert\Length(max: 255)]
        public string $description,
        #[Assert\NotBlank(normalizer: 'trim')]
        public string $prompt,
        #[Assert\NotNull(groups: ['schedule'])]
        public ?ScheduleFrequency $frequency = null,
        // an unknown tier or mode is clamped by ScheduledTaskFormMapper, never refused
        public ?string $model = null,
        public ?string $reasoning = null,
        #[Assert\NotNull(groups: ['once'])]
        #[Assert\GreaterThan('now', groups: ['once'], message: 'form.scheduled_task.once_at.future')]
        #[SerializedName('once_at')]
        public ?\DateTimeImmutable $onceAt = null,
        // "HH:MM"
        #[Assert\NotNull(groups: ['daily', 'weekly', 'monthly'])]
        #[Assert\Regex(pattern: '/^([01]\d|2[0-3]):[0-5]\d$/', groups: ['daily', 'weekly', 'monthly'])]
        public ?string $time = null,
        /** @var list<int> cron dow: 0 = Sunday … 6 = Saturday */
        #[Assert\Count(min: 1, max: 7, groups: ['weekly'])]
        #[Assert\All([new Assert\Type('int'), new Assert\Range(min: 0, max: 6)], groups: ['weekly'])]
        public array $weekdays = [],
        #[Assert\NotNull(groups: ['hourly'])]
        #[Assert\Choice(choices: ScheduledTaskFormMapper::INTERVAL_HOURS, groups: ['hourly'])]
        #[SerializedName('interval_hours')]
        public ?int $intervalHours = null,
        #[Assert\NotNull(groups: ['hourly'])]
        #[Assert\Range(min: 0, max: 59, groups: ['hourly'])]
        public ?int $minute = null,
        // "1".."28" or "last"
        #[Assert\NotNull(groups: ['monthly'])]
        #[Assert\Regex(pattern: '/^(?:[1-9]|1\d|2[0-8]|last)$/', groups: ['monthly'])]
        #[SerializedName('day_of_month')]
        public ?string $dayOfMonth = null,
        // IANA name; absent keeps the task's own
        #[Assert\Timezone]
        public ?string $timezone = null,
        // a local date (Y-m-d): the last day a recurring task runs
        #[Assert\GreaterThanOrEqual('today', groups: ['hourly', 'daily', 'weekly', 'monthly'], message: 'form.scheduled_task.ends_on.future')]
        #[SerializedName('ends_on')]
        public ?\DateTimeImmutable $endsOn = null,
        public TaskTrigger $trigger = TaskTrigger::SCHEDULE,
        // always: every run is notified; when_relevant: only a run that found something to say
        public TaskNotifyMode $notify = TaskNotifyMode::ALWAYS,
        // hand each run the last result delivered and the task's notebook
        public bool $remember = false,
        // null: any feed of the user; ownership is checked by TriggerConfigurator
        #[Assert\Positive]
        #[SerializedName('feed_id')]
        public ?int $feedId = null,
        #[Assert\Positive]
        #[SerializedName('calendar_id')]
        public ?int $calendarId = null,
        #[Assert\NotNull(groups: ['calendar'])]
        #[Assert\Range(min: 0, max: CalendarTrigger::MAX_MINUTES_BEFORE, groups: ['calendar'])]
        #[SerializedName('minutes_before')]
        public ?int $minutesBefore = null,
        /** @var list<string> */
        #[Assert\Count(max: TriggerKeywords::MAX_COUNT)]
        #[Assert\All([new Assert\Type('string'), new Assert\Length(max: TriggerKeywords::MAX_LENGTH)])]
        public array $keywords = [],
    ) {
    }

    public function getGroupSequence(): array
    {
        if (TaskTrigger::SCHEDULE !== $this->trigger) {
            return ['ScheduledTaskRequest', $this->trigger->value];
        }

        return ['ScheduledTaskRequest', 'schedule', ...(null === $this->frequency ? [] : [$this->frequency->value])];
    }

    public function toModel(): ScheduledTaskFormModel
    {
        $model = new ScheduledTaskFormModel();
        $model->title = trim($this->title);
        $model->description = trim($this->description);
        $model->prompt = trim($this->prompt);
        $model->model = $this->model;
        $model->reasoning = $this->reasoning;
        $model->frequency = $this->frequency;
        $model->onceAt = $this->onceAt;
        $model->time = $this->time;
        $model->weekdays = array_values(array_unique($this->weekdays));
        $model->intervalHours = $this->intervalHours;
        $model->minute = $this->minute;
        $model->dayOfMonth = $this->dayOfMonth;
        $model->timezone = $this->timezone;
        $model->endsOn = $this->endsOn;
        $model->trigger = $this->trigger;
        $model->notifyMode = $this->notify;
        $model->remember = $this->remember;
        $model->feedId = $this->feedId;
        $model->calendarId = $this->calendarId;
        $model->minutesBefore = $this->minutesBefore;
        $model->keywords = TriggerKeywords::of($this->keywords);

        return $model;
    }
}

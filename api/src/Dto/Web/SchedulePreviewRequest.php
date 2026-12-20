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
use App\Enum\TaskTrigger;
use App\Schedule\ScheduledTaskFormMapper;
use App\Schedule\ScheduledTaskFormModel;
use Symfony\Component\Serializer\Attribute\SerializedName;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\GroupSequenceProviderInterface;

/**
 * Payload of `POST /api/web/scheduled-tasks/preview`: the schedule fields of ScheduledTaskRequest,
 * without a title or a prompt. Nothing is saved.
 */
#[Assert\GroupSequenceProvider]
final readonly class SchedulePreviewRequest implements GroupSequenceProviderInterface
{
    public function __construct(
        #[Assert\NotNull]
        public ?ScheduleFrequency $frequency = null,
        #[Assert\NotNull(groups: ['once'])]
        #[Assert\GreaterThan('now', groups: ['once'], message: 'form.scheduled_task.once_at.future')]
        #[SerializedName('once_at')]
        public ?\DateTimeImmutable $onceAt = null,
        #[Assert\NotNull(groups: ['daily', 'weekly', 'monthly'])]
        #[Assert\Regex(pattern: '/^([01]\d|2[0-3]):[0-5]\d$/', groups: ['daily', 'weekly', 'monthly'])]
        public ?string $time = null,
        /** @var list<int> */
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
        #[Assert\NotNull(groups: ['monthly'])]
        #[Assert\Regex(pattern: '/^(?:[1-9]|1\d|2[0-8]|last)$/', groups: ['monthly'])]
        #[SerializedName('day_of_month')]
        public ?string $dayOfMonth = null,
        #[Assert\Timezone]
        public ?string $timezone = null,
        #[Assert\GreaterThanOrEqual('today', groups: ['hourly', 'daily', 'weekly', 'monthly'], message: 'form.scheduled_task.ends_on.future')]
        #[SerializedName('ends_on')]
        public ?\DateTimeImmutable $endsOn = null,
    ) {
    }

    public function getGroupSequence(): array
    {
        return ['SchedulePreviewRequest', ...(null === $this->frequency ? [] : [$this->frequency->value])];
    }

    public function toModel(): ScheduledTaskFormModel
    {
        $model = new ScheduledTaskFormModel();
        $model->trigger = TaskTrigger::SCHEDULE;
        $model->frequency = $this->frequency;
        $model->onceAt = $this->onceAt;
        $model->time = $this->time;
        $model->weekdays = array_values(array_unique($this->weekdays));
        $model->intervalHours = $this->intervalHours;
        $model->minute = $this->minute;
        $model->dayOfMonth = $this->dayOfMonth;
        $model->timezone = $this->timezone;
        $model->endsOn = $this->endsOn;

        return $model;
    }
}

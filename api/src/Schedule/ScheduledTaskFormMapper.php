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

namespace App\Schedule;

use App\Ai\Tier\ConfiguredTiers;
use App\Entity\ScheduledTask;
use App\Enum\ScheduleFrequency;
use App\Enum\TaskTrigger;
use App\Enum\TierSurface;
use App\Schedule\Trigger\InvalidTriggerConfigException;
use App\Schedule\Trigger\TriggerConfigurator;
use App\Schedule\Trigger\TriggerKeywords;

/**
 * Converts between ScheduledTask entity and ScheduledTaskFormModel.
 * Manually-created tasks use the owner's timezone (the system one when unknown), so no timezone field is exposed in the form.
 */
final readonly class ScheduledTaskFormMapper
{
    /** divisors of 24, so that "every N hours" is true across midnight */
    public const array INTERVAL_HOURS = [1, 2, 3, 4, 6, 8, 12];

    public function __construct(
        private ScheduleComputer $scheduleComputer,
        private ConfiguredTiers $configuredTiers,
        private TriggerConfigurator $triggers,
    ) {
    }

    public function applyToModel(ScheduledTask $task): ScheduledTaskFormModel
    {
        $model = new ScheduledTaskFormModel();
        $model->title = $task->getTitle();
        $model->description = $task->getDescription();
        $model->prompt = $task->getPrompt();
        // resolves to the default tier when the stored tier is no longer configured
        $tier = $this->configuredTiers->resolve($task->getModel(), TierSurface::WEB);
        $model->model = $tier->name;
        // resolves a mode the model no longer declares; null for a tier that declares none
        $model->reasoning = $tier->reasoning?->resolve($task->getReasoning())->name;

        $model->notifyMode = $task->getNotifyMode();
        $model->remember = $task->isRemember();
        $model->timezone = $task->getTimezone();
        $model->endsOn = null === $task->getEndsAt() ? null : new \DateTimeImmutable($task->getEndsAt()->setTimezone(new \DateTimeZone($task->getTimezone()))->format('Y-m-d'));

        $config = $task->getTriggerConfig();
        $model->trigger = $task->getTriggerType();
        $model->feedId = \is_int($config['feed_id'] ?? null) ? $config['feed_id'] : null;
        $model->calendarId = \is_int($config['calendar_id'] ?? null) ? $config['calendar_id'] : null;
        $model->minutesBefore = \is_int($config['minutes_before'] ?? null) ? $config['minutes_before'] : null;
        $model->keywords = TriggerKeywords::of($config['keywords'] ?? null);

        // no clock to describe: the form's defaults, should the user switch back to one
        if (TaskTrigger::SCHEDULE !== $model->trigger) {
            $model->frequency = ScheduleFrequency::DAILY;
            $model->time = '09:00';
            $model->endsOn = null;

            return $model;
        }

        if (null !== $task->getRunAt()) {
            $model->frequency = ScheduleFrequency::ONCE;
            $model->onceAt = $task->getRunAt();
            $model->endsOn = null;

            return $model;
        }

        $this->readCron($task->getCronExpression() ?? '', $model);

        return $model;
    }

    /**
     * The simplest frequency that says the cron exactly; anything else is CUSTOM, left untouched.
     */
    private function readCron(string $cron, ScheduledTaskFormModel $model): void
    {
        $model->frequency = ScheduleFrequency::CUSTOM;
        $parts = explode(' ', $cron);
        if (5 !== \count($parts) || '*' !== $parts[3]) {
            return;
        }

        [$m, $h, $dom, , $dow] = $parts;
        $minute = $this->integer($m, 0, 59);

        if ('*' === $dom) {
            if (null !== $minute && 1 === preg_match('#^(?:\*|\*/(\d+))$#', $h, $interval) && '*' === $dow) {
                $hours = '*' === $h ? 1 : (int) $interval[1];
                if (\in_array($hours, self::INTERVAL_HOURS, true)) {
                    $model->frequency = ScheduleFrequency::HOURLY;
                    $model->intervalHours = $hours;
                    $model->minute = $minute;
                }

                return;
            }

            $hour = $this->integer($h, 0, 23);
            if (null === $minute || null === $hour) {
                return;
            }
            $model->time = \sprintf('%02d:%02d', $hour, $minute);

            if ('*' === $dow) {
                $model->frequency = ScheduleFrequency::DAILY;

                return;
            }

            $days = $this->parseWeekdays($dow);
            if (null !== $days) {
                $model->frequency = ScheduleFrequency::WEEKLY;
                $model->weekdays = $days;
            }

            return;
        }

        $hour = $this->integer($h, 0, 23);
        $day = 'L' === $dom ? 'last' : (null !== $this->integer($dom, 1, 28) ? $dom : null);
        if (null !== $minute && null !== $hour && null !== $day && '*' === $dow) {
            $model->frequency = ScheduleFrequency::MONTHLY;
            $model->time = \sprintf('%02d:%02d', $hour, $minute);
            $model->dayOfMonth = $day;
        }
    }

    private function integer(string $value, int $min, int $max): ?int
    {
        return 1 === preg_match('/^\d{1,2}$/', $value) && (int) $value >= $min && (int) $value <= $max ? (int) $value : null;
    }

    /**
     * "1-5", "1,3,5", "7": cron's day-of-week list, Sunday as 0 and 7 alike.
     *
     * @return non-empty-list<int>|null
     */
    private function parseWeekdays(string $dow): ?array
    {
        $days = [];
        foreach (explode(',', $dow) as $piece) {
            if (1 !== preg_match('/^(\d)(?:-(\d))?$/', $piece, $m)) {
                return null;
            }
            $from = (int) $m[1];
            $to = (int) ($m[2] ?? $m[1]);
            if ($from > 7 || $to > 7 || $from > $to) {
                return null;
            }
            for ($d = $from; $d <= $to; ++$d) {
                $days[$d % 7] = $d % 7;
            }
        }
        sort($days);

        return [] === $days ? null : $days;
    }

    /**
     * The caller is responsible for persist + flush.
     *
     * @throws InvalidTriggerConfigException
     */
    public function applyToTask(ScheduledTaskFormModel $model, ScheduledTask $task): void
    {
        $task->setTitle($model->title ?? '');
        $task->setDescription($model->description);
        $task->setNotifyMode($model->notifyMode);
        $task->setRemember($model->remember);
        $task->setPrompt($model->prompt ?? '');
        // resolves: covers a single-tier deployment (field absent) or a tier removed since creation
        $tier = $this->configuredTiers->resolve($model->model, TierSurface::WEB);
        $task->setModel($tier->name);
        // an explicit mode name once the tier declares any, so reordering the configuration later never
        // silently changes how an existing task reasons
        $task->setReasoning($tier->reasoning?->resolve($model->reasoning)->name);

        $task->getConversation()?->setTitle($model->title ?? '');

        $this->triggers->apply($task, $model->trigger, [
            'feed_id' => $model->feedId,
            'calendar_id' => $model->calendarId,
            'minutes_before' => $model->minutesBefore,
            'keywords' => $model->keywords,
        ]);

        if (TaskTrigger::SCHEDULE !== $model->trigger) {
            $task->setEndsAt(null);

            return;
        }

        $this->applySchedule($model, $task);
    }

    /**
     * Timezone, cron and next run of a clock task; the caller persists. Also what the live preview
     * runs on a throwaway task, so what is previewed is what gets saved.
     *
     * @throws \InvalidArgumentException
     */
    public function applySchedule(ScheduledTaskFormModel $model, ScheduledTask $task): void
    {
        // an explicit timezone wins, then the task's own, the owner's only for a new task
        $timezone = $model->timezone ?? (null !== $task->getId() ? $task->getTimezone() : ($task->getOwner()?->getTimezone() ?? date_default_timezone_get()));
        $this->scheduleComputer->assertTimezone($timezone);
        $task->setTimezone($timezone);

        $now = new \DateTimeImmutable();

        match ($model->frequency) {
            ScheduleFrequency::ONCE => $this->applyOnce($model, $task),
            ScheduleFrequency::CUSTOM => $this->keepCustom($task, $now),
            ScheduleFrequency::HOURLY, ScheduleFrequency::DAILY, ScheduleFrequency::WEEKLY, ScheduleFrequency::MONTHLY => $this->applyCron($this->cronFor($model), $model, $task, $now),
            null => throw new \InvalidArgumentException('Frequency must be set.'),
        };
    }

    private function applyOnce(ScheduledTaskFormModel $model, ScheduledTask $task): void
    {
        $runAt = $model->onceAt ?? throw new \InvalidArgumentException('onceAt must be set for ONCE frequency.');

        $task
            ->setCronExpression(null)
            ->setEndsAt(null)
            ->setRunAt($runAt)
            ->setNextRunAt($runAt)
            ->setActive(true);
    }

    // the cron stays byte for byte; only the timezone may have moved the next run
    private function keepCustom(ScheduledTask $task, \DateTimeImmutable $now): void
    {
        $cron = $task->getCronExpression() ?? throw new \InvalidArgumentException('A custom schedule needs an existing cron expression.');
        $task->setNextRunAt($this->scheduleComputer->nextCronRun($cron, $task->getTimezone(), $now))->setActive(true);
    }

    private function applyCron(string $cron, ScheduledTaskFormModel $model, ScheduledTask $task, \DateTimeImmutable $now): void
    {
        $next = $this->scheduleComputer->nextCronRun($cron, $task->getTimezone(), $now);
        $endsAt = null === $model->endsOn ? null : new \DateTimeImmutable($model->endsOn->format('Y-m-d').' 23:59:59', new \DateTimeZone($task->getTimezone()));

        $task
            ->setRunAt(null)
            ->setCronExpression($cron)
            ->setEndsAt($endsAt)
            ->setNextRunAt($next)
            ->setActive(null === $endsAt || $next <= $endsAt);
        if (!$task->isActive()) {
            $task->setNextRunAt(null);
        }
    }

    private function cronFor(ScheduledTaskFormModel $model): string
    {
        [$h, $m] = array_map('intval', explode(':', $model->time ?? '09:00', 2));

        return match ($model->frequency) {
            ScheduleFrequency::HOURLY => \sprintf('%d */%d * * *', $model->minute ?? 0, $model->intervalHours ?? 1),
            ScheduleFrequency::WEEKLY => \sprintf('%d %d * * %s', $m, $h, implode(',', [] === $model->weekdays ? [1] : $model->weekdays)),
            ScheduleFrequency::MONTHLY => \sprintf('%d %d %s * *', $m, $h, 'last' === $model->dayOfMonth ? 'L' : (string) ($model->dayOfMonth ?? 1)),
            default => \sprintf('%d %d * * *', $m, $h),
        };
    }
}

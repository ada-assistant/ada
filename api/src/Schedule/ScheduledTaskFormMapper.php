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

            return $model;
        }

        if (null !== $task->getRunAt()) {
            $model->frequency = ScheduleFrequency::ONCE;
            $model->onceAt = $task->getRunAt();

            return $model;
        }

        $cron = $task->getCronExpression() ?? '';
        $parts = explode(' ', $cron);

        if (5 === \count($parts)) {
            [$m, $h, $dom, $mon, $dow] = $parts;

            if ('*' === $dom && '*' === $mon) {
                $timeStr = $this->buildTimeString($h, $m);

                if ('*' === $dow) {
                    $model->frequency = ScheduleFrequency::DAILY;
                    $model->time = $timeStr;

                    return $model;
                }

                if (is_numeric($dow)) {
                    // cron dow 0 and 7 both mean Sunday
                    $model->frequency = ScheduleFrequency::WEEKLY;
                    $model->time = $timeStr;
                    $model->weekday = 7 === (int) $dow ? 0 : (int) $dow;

                    return $model;
                }
            }
        }

        // cron the simplified form cannot represent: fall back to DAILY, extract a time if possible
        $model->frequency = ScheduleFrequency::DAILY;
        $model->hasAdvancedCron = true;

        if (5 === \count($parts)) {
            [$m, $h] = $parts;
            $model->time = $this->buildTimeString($h, $m);
        } else {
            $model->time = '09:00';
        }

        return $model;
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
        $task->setPrompt($model->prompt ?? '');
        $task->setTimezone($task->getOwner()?->getTimezone() ?? date_default_timezone_get());

        // resolves: covers a single-tier deployment (field absent) or a tier removed since creation
        $tier = $this->configuredTiers->resolve($model->model, TierSurface::WEB);
        $task->setModel($tier->name);
        // an explicit mode name once the tier declares any, so reordering config.json later never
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
            return;
        }

        $now = new \DateTimeImmutable();

        match ($model->frequency) {
            ScheduleFrequency::ONCE => $this->applyOnce($model, $task, $now),
            ScheduleFrequency::DAILY => $this->applyDaily($model, $task, $now),
            ScheduleFrequency::WEEKLY => $this->applyWeekly($model, $task, $now),
            null => throw new \InvalidArgumentException('Frequency must be set.'),
        };
    }

    private function applyOnce(ScheduledTaskFormModel $model, ScheduledTask $task, \DateTimeImmutable $now): void
    {
        $runAt = $model->onceAt ?? throw new \InvalidArgumentException('onceAt must be set for ONCE frequency.');

        $task
            ->setCronExpression(null)
            ->setRunAt($runAt)
            ->setNextRunAt($runAt)
            ->setActive(true);
    }

    private function applyDaily(ScheduledTaskFormModel $model, ScheduledTask $task, \DateTimeImmutable $now): void
    {
        $time = $model->time ?? '09:00';
        [$h, $m] = array_map('intval', explode(':', $time, 2));
        $cron = \sprintf('%d %d * * *', $m, $h);
        $nextRunAt = $this->scheduleComputer->nextCronRun($cron, $task->getTimezone(), $now);

        $task
            ->setRunAt(null)
            ->setCronExpression($cron)
            ->setNextRunAt($nextRunAt)
            ->setActive(true);
    }

    private function applyWeekly(ScheduledTaskFormModel $model, ScheduledTask $task, \DateTimeImmutable $now): void
    {
        $time = $model->time ?? '09:00';
        $weekday = $model->weekday ?? 1;
        [$h, $m] = array_map('intval', explode(':', $time, 2));
        $cron = \sprintf('%d %d * * %d', $m, $h, $weekday);
        $nextRunAt = $this->scheduleComputer->nextCronRun($cron, $task->getTimezone(), $now);

        $task
            ->setRunAt(null)
            ->setCronExpression($cron)
            ->setNextRunAt($nextRunAt)
            ->setActive(true);
    }

    private function buildTimeString(string $h, string $m): string
    {
        if (is_numeric($h) && is_numeric($m)) {
            return \sprintf('%02d:%02d', (int) $h, (int) $m);
        }

        return '09:00';
    }
}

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

use App\Entity\ScheduledTask;
use App\Enum\ScheduleFrequency;
use App\Enum\TaskTrigger;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * "Chaque jour à 07:30", "Chaque lundi à 09:00", "Le 12 oct. 2026, 14:00": the schedule of a task
 * in a sentence, in the owner's language.
 */
final readonly class ScheduleLabelFormatter
{
    private const array WEEKDAYS = ['sunday', 'monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday'];

    public function __construct(
        private ScheduledTaskFormMapper $mapper,
        private TranslatorInterface $translator,
    ) {
    }

    public function format(ScheduledTask $task, ?string $locale = null): string
    {
        $model = $this->mapper->applyToModel($task);

        if (TaskTrigger::SCHEDULE !== $model->trigger) {
            return $this->translator->trans('scheduled_task.trigger_label.'.$model->trigger->value, [
                'minutes' => $model->minutesBefore ?? 0,
            ], locale: $locale);
        }

        // the simplified form cannot say it: the raw expression is the honest answer
        if ($model->hasAdvancedCron) {
            return (string) $task->getCronExpression();
        }

        return match ($model->frequency) {
            ScheduleFrequency::ONCE => $this->translator->trans('scheduled_task.frequency.once_at', [
                'datetime' => $this->onceAt($task, $locale),
            ], locale: $locale),
            ScheduleFrequency::WEEKLY => $this->translator->trans('scheduled_task.frequency.weekly_at', [
                'weekday' => $this->translator->trans('form.scheduled_task.weekday.'.self::WEEKDAYS[$model->weekday ?? 1], locale: $locale),
                'time' => $model->time ?? '',
            ], locale: $locale),
            default => $this->translator->trans('scheduled_task.frequency.daily_at', ['time' => $model->time ?? ''], locale: $locale),
        };
    }

    private function onceAt(ScheduledTask $task, ?string $locale): string
    {
        $runAt = $task->getRunAt();
        if (null === $runAt) {
            return '';
        }

        $formatter = new \IntlDateFormatter($locale ?? 'en', \IntlDateFormatter::MEDIUM, \IntlDateFormatter::SHORT, $task->getTimezone());

        return (string) $formatter->format($runAt);
    }
}

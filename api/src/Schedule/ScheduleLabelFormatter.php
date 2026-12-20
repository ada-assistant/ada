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
        // a user who never picked a language is answered in the one of the request
        $locale ??= \Locale::getDefault();
        $model = $this->mapper->applyToModel($task);

        if (TaskTrigger::SCHEDULE !== $model->trigger) {
            return $this->translator->trans('scheduled_task.trigger_label.'.$model->trigger->value, [
                'minutes' => $model->minutesBefore ?? 0,
            ], locale: $locale);
        }

        $label = match ($model->frequency) {
            ScheduleFrequency::ONCE => $this->translator->trans('scheduled_task.frequency.once_at', [
                'datetime' => $this->onceAt($task, $locale),
            ], locale: $locale),
            ScheduleFrequency::HOURLY => $this->translator->trans('scheduled_task.frequency.hourly', [
                'hours' => $model->intervalHours ?? 1,
                'minute' => $model->minute ?? 0,
            ], locale: $locale),
            ScheduleFrequency::WEEKLY => $this->weekly($model, $locale),
            ScheduleFrequency::MONTHLY => $this->translator->trans('last' === $model->dayOfMonth ? 'scheduled_task.frequency.monthly_last' : 'scheduled_task.frequency.monthly_on', [
                'day' => (int) $model->dayOfMonth,
                'time' => $model->time ?? '',
            ], locale: $locale),
            ScheduleFrequency::CUSTOM => $this->translator->trans('scheduled_task.frequency.custom', ['cron' => (string) $task->getCronExpression()], locale: $locale),
            default => $this->translator->trans('scheduled_task.frequency.daily_at', ['time' => $model->time ?? ''], locale: $locale),
        };

        if (null === $model->endsOn || ScheduleFrequency::ONCE === $model->frequency) {
            return $label;
        }

        $date = (new \IntlDateFormatter($locale, \IntlDateFormatter::MEDIUM, \IntlDateFormatter::NONE, $task->getTimezone()))->format($model->endsOn->setTime(12, 0));

        return $this->translator->trans('scheduled_task.frequency.until', ['label' => $label, 'date' => (string) $date], locale: $locale);
    }

    private function weekly(ScheduledTaskFormModel $model, ?string $locale): string
    {
        $days = $model->weekdays;
        $time = $model->time ?? '';

        if (7 === \count($days)) {
            return $this->translator->trans('scheduled_task.frequency.daily_at', ['time' => $time], locale: $locale);
        }
        if (1 === \count($days)) {
            return $this->translator->trans('scheduled_task.frequency.weekly_at', ['weekday' => $this->dayName($days[0], $locale), 'time' => $time], locale: $locale);
        }

        // Monday-first, so that "Monday to Friday" is one run and Sunday closes the week
        $ordered = array_map(static fn (int $d): int => 0 === $d ? 7 : $d, $days);
        sort($ordered);

        $parts = [];
        foreach ($this->runs($ordered) as [$from, $to]) {
            if ($to - $from >= 2) {
                $parts[] = $this->translator->trans('scheduled_task.frequency.weekday_range', ['from' => $this->dayName($from % 7, $locale), 'to' => $this->dayName($to % 7, $locale)], locale: $locale);

                continue;
            }
            foreach (range($from, $to) as $day) {
                $parts[] = $this->dayName($day % 7, $locale);
            }
        }

        $label = $this->translator->trans('scheduled_task.frequency.weekdays_at', [
            'days' => (new \IntlListFormatter($locale ?? 'en', \IntlListFormatter::TYPE_AND, \IntlListFormatter::WIDTH_WIDE))->format($parts),
            'time' => $time,
        ], locale: $locale);

        return mb_strtoupper(mb_substr($label, 0, 1)).mb_substr($label, 1);
    }

    /**
     * @param list<int> $sorted
     *
     * @return list<array{int, int}> consecutive stretches
     */
    private function runs(array $sorted): array
    {
        $runs = [];
        foreach ($sorted as $day) {
            $last = array_key_last($runs);
            if (null !== $last && $runs[$last][1] === $day - 1) {
                $runs[$last][1] = $day;
            } else {
                $runs[] = [$day, $day];
            }
        }

        return $runs;
    }

    private function dayName(int $day, ?string $locale): string
    {
        $name = $this->translator->trans('form.scheduled_task.weekday.'.self::WEEKDAYS[$day], locale: $locale);

        // French day names are lower case inside a sentence
        return str_starts_with($locale ?? 'en', 'fr') ? mb_strtolower($name) : $name;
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

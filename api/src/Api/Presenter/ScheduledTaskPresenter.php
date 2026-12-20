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

namespace App\Api\Presenter;

use App\Api\Resource\ScheduledTaskResource;
use App\Api\Resource\ScheduledTaskRunResource;
use App\Api\Resource\SchedulePresetResource;
use App\Api\Resource\TaskDraftResource;
use App\Entity\ScheduledTask;
use App\Entity\ScheduledTaskRun;
use App\Enum\ScheduledTaskRunStatus;
use App\Schedule\Draft\TaskDraft;
use App\Schedule\ScheduledTaskFormMapper;
use App\Schedule\ScheduleLabelFormatter;
use App\Schedule\SchedulePreset;
use Symfony\Contracts\Translation\TranslatorInterface;

final readonly class ScheduledTaskPresenter
{
    public function __construct(
        private ScheduledTaskFormMapper $mapper,
        private ScheduleLabelFormatter $labels,
        private TranslatorInterface $translator,
    ) {
    }

    public function present(ScheduledTask $task, ?ScheduledTaskRun $latestRun = null): ScheduledTaskResource
    {
        $model = $this->mapper->applyToModel($task);

        return new ScheduledTaskResource(
            $task->getId(),
            (string) $task->getTitle(),
            (string) $task->getDescription(),
            (string) $task->getPrompt(),
            (string) $model->model,
            $model->reasoning,
            (string) $model->frequency?->value,
            $model->onceAt?->format(\DATE_ATOM),
            $model->time,
            $model->weekdays,
            $model->intervalHours,
            $model->minute,
            $model->dayOfMonth,
            $task->getTimezone(),
            $model->endsOn?->format('Y-m-d'),
            $this->labels->format($task, $task->getOwner()?->getLocale()),
            $task->getNotifyMode()->value,
            $task->isRemember(),
            $task->isActive(),
            $task->getNextRunAt()?->format(\DATE_ATOM),
            $task->getLastRunAt()?->format(\DATE_ATOM),
            $task->getConversation()?->getUuid()->toRfc4122(),
            ($task->getCreatedAt() ?? new \DateTimeImmutable())->format(\DATE_ATOM),
            $model->trigger->value,
            $model->feedId,
            $model->calendarId,
            $model->minutesBefore,
            $model->keywords,
            null !== $task->getWebhookTokenHash(),
            null === $latestRun ? null : $this->run($latestRun),
            ScheduledTaskRunStatus::RUNNING === $latestRun?->getStatus() ? $latestRun->getId() : null,
        );
    }

    public function run(ScheduledTaskRun $run): ScheduledTaskRunResource
    {
        return new ScheduledTaskRunResource(
            $run->getId(),
            $run->getStatus()->value,
            $run->getStartedAt()->format(\DATE_ATOM),
            $run->getFinishedAt()?->format(\DATE_ATOM),
            $run->getDurationMs(),
            $run->getErrorMessage(),
            self::excerpt($run->getOutput()),
            $run->getConversation()?->getUuid()->toRfc4122(),
            $run->getConversation()?->getId(),
            $run->getTriggerType()->value ?? 'manual',
        );
    }

    /**
     * The first 300 characters of an answer as plain text, for a history row.
     */
    public static function excerpt(?string $markdown): ?string
    {
        if (null === $markdown || '' === trim($markdown)) {
            return null;
        }

        $text = preg_replace('/!?\[([^\]]*)\]\([^)]*\)/', '$1', $markdown) ?? $markdown;
        $text = preg_replace('/[`*_~>#|]+/', '', $text) ?? $text;
        $text = trim(preg_replace('/\s+/', ' ', $text) ?? $text);

        return mb_strlen($text) > 300 ? rtrim(mb_substr($text, 0, 300)).'…' : $text;
    }

    public function draft(TaskDraft $draft): TaskDraftResource
    {
        $f = $draft->fields;

        return new TaskDraftResource(
            $f['title'] ?? null,
            $f['description'] ?? null,
            $f['prompt'] ?? null,
            $f['trigger'] ?? null,
            $f['frequency'] ?? null,
            $f['time'] ?? null,
            $f['weekdays'] ?? null,
            $f['interval_hours'] ?? null,
            $f['minute'] ?? null,
            $f['day_of_month'] ?? null,
            $f['once_at'] ?? null,
            $f['ends_on'] ?? null,
            $f['feed_id'] ?? null,
            $f['calendar_id'] ?? null,
            $f['minutes_before'] ?? null,
            $f['keywords'] ?? null,
            $f['notify'] ?? null,
            $f['remember'] ?? null,
            $f['model'] ?? null,
            $f['reasoning'] ?? null,
        );
    }

    public function preset(SchedulePreset $preset): SchedulePresetResource
    {
        return new SchedulePresetResource(
            $preset->id,
            $preset->icon,
            $this->translator->trans($preset->titleKey),
            $this->translator->trans($preset->descriptionKey),
            $this->translator->trans($preset->promptKey),
            $preset->frequency->value,
            $preset->time,
            $preset->weekdays,
        );
    }
}

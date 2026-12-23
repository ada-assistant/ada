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

namespace App\Schedule\Trigger;

use App\Entity\ScheduledTask;
use App\Enum\NotificationImportance;
use App\Enum\NotificationKind;
use App\Notification\NotificationDispatcher;
use App\Repository\ScheduledTaskRepository;
use App\Repository\ScheduledTaskRunRepository;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Every triggered run spends tokens, and a feed or a webhook caller sets the pace, not the owner:
 * past the daily ceiling the task is switched off and its owner told.
 */
class TriggerGuard
{
    public const string REASON_QUOTA = 'quota';
    public const string REASON_SOURCE_MISSING = 'source_missing';

    public function __construct(
        private readonly ScheduledTaskRepository $tasks,
        private readonly ScheduledTaskRunRepository $runs,
        private readonly NotificationDispatcher $notifications,
        private readonly TranslatorInterface $translator,
        private readonly LoggerInterface $logger,
        #[Autowire('%env(int:ada:ADA_TRIGGERS_MAX_RUNS_PER_DAY)%')]
        private readonly int $maxRunsPerDay = 24,
    ) {
    }

    public function allow(ScheduledTask $task, \DateTimeImmutable $now): bool
    {
        if ($this->runs->countTriggeredSince($task, $now->modify('-24 hours')) < $this->maxRunsPerDay) {
            return true;
        }

        $this->suspend($task, self::REASON_QUOTA);

        return false;
    }

    /**
     * @param self::REASON_* $reason
     */
    public function suspend(ScheduledTask $task, string $reason): void
    {
        $this->tasks->persistSuspension($task);
        $this->logger->warning('A triggered task was switched off.', ['task_id' => $task->getId(), 'reason' => $reason]);

        $owner = $task->getOwner();
        if (null === $owner) {
            return;
        }

        $locale = $owner->getLocale();
        $this->notifications->notify(
            user: $owner,
            subject: $this->translator->trans('notification.scheduled_task.suspended.subject', ['title' => $task->getTitle() ?? ''], locale: $locale),
            content: $this->translator->trans('notification.scheduled_task.suspended.'.$reason, ['max' => $this->maxRunsPerDay], locale: $locale),
            importance: NotificationImportance::HIGH,
            url: '/scheduled-tasks/'.$task->getId(),
            kind: NotificationKind::SYSTEM,
        );
    }
}

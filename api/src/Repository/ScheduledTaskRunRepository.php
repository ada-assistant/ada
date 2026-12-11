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

namespace App\Repository;

use App\Entity\ScheduledTask;
use App\Entity\ScheduledTaskRun;
use App\Entity\User;
use App\Enum\ScheduledTaskRunStatus;
use App\Enum\TaskTrigger;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<ScheduledTaskRun>
 */
class ScheduledTaskRunRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, ScheduledTaskRun::class);
    }

    /**
     * @return list<ScheduledTaskRun>
     */
    public function findRecentByTask(ScheduledTask $task, int $limit = 5): array
    {
        return $this->createQueryBuilder('r')
            ->andWhere('r.task = :task')
            ->setParameter('task', $task)
            ->orderBy('r.startedAt', \SortDirection::Descending)
            ->setMaxResults($limit)
            ->getQuery()
            ->getResult();
    }

    /**
     * Finished runs of a task and how many of them succeeded.
     *
     * @return array{run_count: int, success_count: int}
     */
    public function statsFor(ScheduledTask $task): array
    {
        /** @var array{total: int|string|null, ok: int|string|null} $row */
        $row = $this->createQueryBuilder('r')
            ->select('COUNT(r.id) AS total', 'SUM(CASE WHEN r.status = :success THEN 1 ELSE 0 END) AS ok')
            ->andWhere('r.task = :task')
            ->andWhere('r.status != :running')
            ->setParameter('task', $task)
            ->setParameter('success', ScheduledTaskRunStatus::SUCCESS)
            ->setParameter('running', ScheduledTaskRunStatus::RUNNING)
            ->getQuery()
            ->getSingleResult();

        return ['run_count' => (int) $row['total'], 'success_count' => (int) $row['ok']];
    }

    /**
     * @param list<ScheduledTask> $tasks
     *
     * @return array<int, ScheduledTaskRun>
     */
    public function findLatestByTasks(array $tasks): array
    {
        if ([] === $tasks) {
            return [];
        }

        /** @var list<ScheduledTaskRun> $runs */
        $runs = $this->createQueryBuilder('r')
            ->andWhere('r.task IN (:tasks)')
            ->setParameter('tasks', $tasks)
            ->orderBy('r.startedAt', \SortDirection::Descending)
            ->getQuery()
            ->getResult();

        $latest = [];
        foreach ($runs as $run) {
            $taskId = $run->getTask()?->getId();
            if (null !== $taskId && !isset($latest[$taskId])) {
                $latest[$taskId] = $run;
            }
        }

        return $latest;
    }

    /**
     * @return list<ScheduledTaskRun>
     */
    public function findRecentByOwner(User $owner, int $limit = 20): array
    {
        return $this->createQueryBuilder('r')
            ->join('r.task', 't')
            ->andWhere('t.owner = :owner')
            ->setParameter('owner', $owner)
            ->orderBy('r.startedAt', \SortDirection::Descending)
            ->setMaxResults($limit)
            ->getQuery()
            ->getResult();
    }

    /**
     * true once a run has already claimed this scheduled occurrence — a re-delivery
     * of the same job (redelivery timeout exceeded) must not re-execute it.
     */
    public function existsForOccurrence(ScheduledTask $task, \DateTimeImmutable $scheduledFor): bool
    {
        $count = $this->createQueryBuilder('r')
            ->select('COUNT(r.id)')
            ->andWhere('r.task = :task')
            ->andWhere('r.scheduledFor = :scheduledFor')
            ->setParameter('task', $task)
            ->setParameter('scheduledFor', $scheduledFor)
            ->getQuery()
            ->getSingleScalarResult();

        return $count > 0;
    }

    /**
     * bulk-fails runs orphaned by a worker that died mid-execution (would stay RUNNING forever).
     *
     * @return int the number of runs updated
     */
    public function failStaleRunning(\DateTimeImmutable $threshold, \DateTimeImmutable $now, string $reason): int
    {
        return (int) $this->createQueryBuilder('r')
            ->update()
            ->set('r.status', ':failure')
            ->set('r.finishedAt', ':now')
            ->set('r.errorMessage', ':reason')
            ->where('r.status = :running')
            ->andWhere('r.startedAt < :threshold')
            ->setParameter('failure', ScheduledTaskRunStatus::FAILURE->value)
            ->setParameter('running', ScheduledTaskRunStatus::RUNNING->value)
            ->setParameter('now', $now)
            ->setParameter('threshold', $threshold)
            ->setParameter('reason', $reason)
            ->getQuery()
            ->execute();
    }

    // the runs a trigger other than the clock started; a manual run and a cron occurrence are not metered
    public function countTriggeredSince(ScheduledTask $task, \DateTimeImmutable $since): int
    {
        return (int) $this->createQueryBuilder('r')
            ->select('COUNT(r.id)')
            ->andWhere('r.task = :task')
            ->andWhere('r.triggerType IN (:types)')
            ->andWhere('r.startedAt >= :since')
            ->setParameter('task', $task)
            ->setParameter('types', [TaskTrigger::FEED, TaskTrigger::CALENDAR, TaskTrigger::WEBHOOK])
            ->setParameter('since', $since)
            ->getQuery()
            ->getSingleScalarResult();
    }
}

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
     * A page of a task's runs, newest first, older than a cursor.
     *
     * @param 'all'|'success'|'failure'|'silent' $status
     *
     * @return list<ScheduledTaskRun> up to $limit + 1 rows: the extra one says there is more
     */
    public function findPage(ScheduledTask $task, string $status = 'all', ?int $beforeId = null, int $limit = 20): array
    {
        $qb = $this->createQueryBuilder('r')
            ->andWhere('r.task = :task')
            ->setParameter('task', $task)
            ->orderBy('r.id', \SortDirection::Descending)
            ->setMaxResults($limit + 1);

        if (null !== $beforeId) {
            $qb->andWhere('r.id < :before')->setParameter('before', $beforeId);
        }

        match ($status) {
            'success' => $qb->andWhere('r.status = :status')->setParameter('status', ScheduledTaskRunStatus::SUCCESS),
            'failure' => $qb->andWhere('r.status = :status')->setParameter('status', ScheduledTaskRunStatus::FAILURE),
            'silent' => $qb->andWhere('r.status = :status')->setParameter('status', ScheduledTaskRunStatus::SILENT),
            default => null,
        };

        return $qb->getQuery()->getResult();
    }

    /**
     * The runs of the same task just before and just after this one, by id.
     *
     * @return array{previous: int|null, next: int|null}
     */
    public function neighbours(ScheduledTaskRun $run): array
    {
        $find = fn (string $operator, \SortDirection $order): ?int => $this->createQueryBuilder('r')
            ->select('r.id')
            ->andWhere('r.task = :task')
            ->andWhere('r.id '.$operator.' :id')
            ->setParameter('task', $run->getTask())
            ->setParameter('id', $run->getId())
            ->orderBy('r.id', $order)
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult()['id'] ?? null;

        return ['previous' => $find('<', \SortDirection::Descending), 'next' => $find('>', \SortDirection::Ascending)];
    }

    public function findRunning(ScheduledTask $task): ?ScheduledTaskRun
    {
        return $this->createQueryBuilder('r')
            ->andWhere('r.task = :task')
            ->andWhere('r.status = :running')
            ->setParameter('task', $task)
            ->setParameter('running', ScheduledTaskRunStatus::RUNNING)
            ->orderBy('r.id', \SortDirection::Descending)
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();
    }

    /**
     * The runs a worker left in RUNNING past a threshold, with who owns them and where they ran: read
     * before failStaleRunning() turns them over, so each can be announced.
     *
     * @return list<array{run: int, task: int, owner: int, conversation: int|null}>
     */
    public function findStaleRunning(\DateTimeImmutable $threshold): array
    {
        /** @var list<array{run: int, task: int, owner: int, conversation: int|null}> $rows */
        $rows = $this->createQueryBuilder('r')
            ->select('r.id AS run', 'IDENTITY(r.task) AS task', 'IDENTITY(t.owner) AS owner', 'IDENTITY(r.conversation) AS conversation')
            ->join('r.task', 't')
            ->andWhere('r.status = :running')
            ->andWhere('r.startedAt < :threshold')
            ->setParameter('running', ScheduledTaskRunStatus::RUNNING)
            ->setParameter('threshold', $threshold)
            ->getQuery()
            ->getArrayResult();

        return array_map(static fn (array $row): array => ['run' => (int) $row['run'], 'task' => (int) $row['task'], 'owner' => (int) $row['owner'], 'conversation' => null === $row['conversation'] ? null : (int) $row['conversation']], $rows);
    }

    /**
     * The run, only if its task is the user's: an id of someone else's is the same answer as no id.
     */
    public function findOneByIdAndOwner(int $id, User $owner): ?ScheduledTaskRun
    {
        return $this->createQueryBuilder('r')
            ->join('r.task', 't')
            ->andWhere('r.id = :id')
            ->andWhere('t.owner = :owner')
            ->setParameter('id', $id)
            ->setParameter('owner', $owner)
            ->getQuery()
            ->getOneOrNullResult();
    }

    public function findLastSuccessful(ScheduledTask $task): ?ScheduledTaskRun
    {
        return $this->createQueryBuilder('r')
            ->andWhere('r.task = :task')
            ->andWhere('r.status = :success')
            ->setParameter('task', $task)
            ->setParameter('success', ScheduledTaskRunStatus::SUCCESS)
            ->orderBy('r.id', \SortDirection::Descending)
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();
    }

    /**
     * The runs that found nothing to say since the last delivered result, and when the first one ran.
     *
     * @return array{count: int, since: \DateTimeImmutable|null}
     */
    public function silentStreak(ScheduledTask $task): array
    {
        $delivered = (int) $this->createQueryBuilder('r')
            ->select('MAX(r.id)')
            ->andWhere('r.task = :task')
            ->andWhere('r.status = :success')
            ->setParameter('task', $task)
            ->setParameter('success', ScheduledTaskRunStatus::SUCCESS)
            ->getQuery()
            ->getSingleScalarResult();

        /** @var array{n: int|string, since: string|null} $row */
        $row = $this->createQueryBuilder('r')
            ->select('COUNT(r.id) AS n', 'MIN(r.startedAt) AS since')
            ->andWhere('r.task = :task')
            ->andWhere('r.status = :silent')
            ->andWhere('r.id > :delivered')
            ->setParameter('task', $task)
            ->setParameter('silent', ScheduledTaskRunStatus::SILENT)
            ->setParameter('delivered', $delivered)
            ->getQuery()
            ->getSingleResult();

        return ['count' => (int) $row['n'], 'since' => null === $row['since'] ? null : new \DateTimeImmutable($row['since'])];
    }

    public function findLatestFinished(ScheduledTask $task): ?ScheduledTaskRun
    {
        return $this->createQueryBuilder('r')
            ->andWhere('r.task = :task')
            ->andWhere('r.status != :running')
            ->setParameter('task', $task)
            ->setParameter('running', ScheduledTaskRunStatus::RUNNING)
            ->orderBy('r.id', \SortDirection::Descending)
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();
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
            ->select('COUNT(r.id) AS total', 'SUM(CASE WHEN r.status IN (:ok) THEN 1 ELSE 0 END) AS ok')
            ->andWhere('r.task = :task')
            ->andWhere('r.status != :running')
            ->setParameter('task', $task)
            ->setParameter('ok', [ScheduledTaskRunStatus::SUCCESS, ScheduledTaskRunStatus::SILENT])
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

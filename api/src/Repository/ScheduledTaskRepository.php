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

use App\Entity\Conversation;
use App\Entity\ScheduledTask;
use App\Entity\User;
use App\Enum\TaskTrigger;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<ScheduledTask>
 */
class ScheduledTaskRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, ScheduledTask::class);
    }

    public function findOneByConversation(Conversation $conversation): ?ScheduledTask
    {
        return $this->findOneBy(['conversation' => $conversation]);
    }

    /**
     * @return list<ScheduledTask>
     */
    public function findDue(\DateTimeImmutable $now): array
    {
        return $this->createQueryBuilder('t')
            // a blocked account runs nothing; its tasks stay as they are for the day it is unblocked
            ->innerJoin('t.owner', 'o')
            ->andWhere('o.isBlocked = false')
            ->andWhere('t.active = true')
            ->andWhere('t.triggerType = :schedule')
            ->setParameter('schedule', TaskTrigger::SCHEDULE)
            ->andWhere('t.nextRunAt IS NOT NULL')
            ->andWhere('t.nextRunAt <= :now')
            ->setParameter('now', $now)
            ->orderBy('t.nextRunAt', \SortDirection::Ascending)
            ->getQuery()
            ->getResult();
    }

    /**
     * @return list<ScheduledTask>
     */
    public function findByOwner(User $owner): array
    {
        return $this->createQueryBuilder('t')
            ->andWhere('t.owner = :owner')
            ->setParameter('owner', $owner)
            // a task with no next run (a trigger other than a schedule) leads its group on every
            // engine (PostgreSQL would sort its NULL last)
            ->addSelect('CASE WHEN t.nextRunAt IS NULL THEN 0 ELSE 1 END AS HIDDEN hasNextRun')
            ->orderBy('t.active', \SortDirection::Descending)
            ->addOrderBy('hasNextRun', \SortDirection::Ascending)
            ->addOrderBy('t.nextRunAt', \SortDirection::Ascending)
            ->getQuery()
            ->getResult();
    }

    /** owner-scoped lookup — the security guard for all edit/delete tools */
    public function findOneByIdAndOwner(int $id, User $owner): ?ScheduledTask
    {
        return $this->findOneBy(['id' => $id, 'owner' => $owner]);
    }

    /** dedup guard: same title/prompt/nextRunAt when the model retries within a turn or after redelivery */
    public function findActiveDuplicate(
        User $owner,
        \DateTimeImmutable $nextRunAt,
        string $title,
        string $prompt,
    ): ?ScheduledTask {
        return $this->createQueryBuilder('t')
            ->andWhere('t.owner = :owner')
            ->andWhere('t.active = true')
            ->andWhere('t.title = :title')
            ->andWhere('t.prompt = :prompt')
            ->andWhere('t.nextRunAt = :nextRunAt')
            ->setParameter('owner', $owner)
            ->setParameter('title', $title)
            ->setParameter('prompt', $prompt)
            ->setParameter('nextRunAt', $nextRunAt)
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();
    }

    /**
     * @return list<ScheduledTask>
     */
    public function findPollable(): array
    {
        return $this->createQueryBuilder('t')
            ->innerJoin('t.owner', 'o')
            ->andWhere('o.isBlocked = false')
            ->andWhere('t.active = true')
            ->andWhere('t.triggerType IN (:types)')
            ->setParameter('types', [TaskTrigger::FEED, TaskTrigger::CALENDAR])
            ->orderBy('t.id', \SortDirection::Ascending)
            ->getQuery()
            ->getResult();
    }

    public function findOneByWebhookTokenHash(string $hash): ?ScheduledTask
    {
        return $this->findOneBy(['webhookTokenHash' => $hash, 'triggerType' => TaskTrigger::WEBHOOK]);
    }

    /**
     * targeted UPDATEs that leave the entity alone: the cursor is written before the run is dispatched,
     * so a poll that fails later never replays what it saw.
     *
     * @param array<string, mixed>|null $cursor
     */
    public function persistTriggerCursor(ScheduledTask $task, ?array $cursor): void
    {
        $this->createQueryBuilder('t')
            ->update()
            ->set('t.triggerCursor', ':cursor')
            ->where('t.id = :id')
            ->setParameter('cursor', $cursor, Types::JSON)
            ->setParameter('id', $task->getId())
            ->getQuery()
            ->execute();
    }

    public function persistLastRun(ScheduledTask $task, \DateTimeImmutable $at): void
    {
        $this->createQueryBuilder('t')
            ->update()
            ->set('t.lastRunAt', ':at')
            ->where('t.id = :id')
            ->setParameter('at', $at, Types::DATETIME_IMMUTABLE)
            ->setParameter('id', $task->getId())
            ->getQuery()
            ->execute();
    }

    public function persistSuspension(ScheduledTask $task): void
    {
        $this->createQueryBuilder('t')
            ->update()
            ->set('t.active', 'false')
            ->where('t.id = :id')
            ->setParameter('id', $task->getId())
            ->getQuery()
            ->execute();
    }
}

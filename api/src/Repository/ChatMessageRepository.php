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

use App\Doctrine\LikePattern;
use App\Entity\ChatMessage;
use App\Entity\Conversation;
use App\Entity\ScheduledTask;
use App\Entity\User;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<ChatMessage>
 */
class ChatMessageRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, ChatMessage::class);
    }

    /**
     * The persisted steps of the answers a scheduled task gave since a date, for one task or all of
     * the owner's. Only those naming a `sources` key, filtered here: a json column has no LIKE on PostgreSQL.
     *
     * @return list<array{task_id: int, title: string, steps: list<array<string, mixed>>|null}>
     */
    public function findScheduledTaskSteps(User $owner, \DateTimeImmutable $since, ?ScheduledTask $task = null): array
    {
        $query = $this->getEntityManager()->createQueryBuilder()
            ->select('t.id AS task_id', 't.title AS title', 'm.steps AS steps')
            ->from(ScheduledTask::class, 't')
            ->innerJoin(ChatMessage::class, 'm', 'WITH', 'm.conversation = t.conversation')
            ->andWhere('t.owner = :owner')
            ->andWhere('m.role = :role')
            ->andWhere('m.createdAt >= :since')
            ->andWhere('m.steps IS NOT NULL')
            ->setParameter('owner', $owner)
            ->setParameter('role', 'assistant')
            ->setParameter('since', $since);

        if (null !== $task) {
            $query->andWhere('t = :task')->setParameter('task', $task);
        }

        /** @var list<array{task_id: int, title: string, steps: list<array<string, mixed>>|null}> $rows */
        $rows = $query->getQuery()->getResult();

        return array_values(array_filter(
            $rows,
            static fn (array $row): bool => str_contains(json_encode($row['steps'], \JSON_THROW_ON_ERROR), '"sources"'),
        ));
    }

    public function countNonErrorAssistant(Conversation $conversation): int
    {
        return (int) $this->createQueryBuilder('m')
            ->select('COUNT(m.id)')
            ->andWhere('m.conversation = :conversation')
            ->andWhere('m.role = :role')
            ->andWhere('m.error = false')
            ->setParameter('conversation', $conversation)
            ->setParameter('role', 'assistant')
            ->getQuery()
            ->getSingleScalarResult();
    }

    public function countNonErrorAfterId(Conversation $conversation, int $afterId): int
    {
        $qb = $this->createQueryBuilder('m')
            ->select('COUNT(m.id)')
            ->andWhere('m.conversation = :conversation')
            ->andWhere('m.error = false')
            ->setParameter('conversation', $conversation);

        if ($afterId > 0) {
            $qb->andWhere('m.id > :afterId')->setParameter('afterId', $afterId);
        }

        return (int) $qb->getQuery()->getSingleScalarResult();
    }

    /**
     * Total content length of the unsummarized window, for a token-based compaction trigger —
     * measuring it without hydrating every message just to call mb_strlen() on it.
     */
    /**
     * What the rows after the watermark weigh once replayed: their text and their tool rounds.
     */
    public function sumReplayLengthAfterId(Conversation $conversation, int $afterId): int
    {
        $qb = $this->createQueryBuilder('m')
            ->select('COALESCE(SUM(LENGTH(m.content) + COALESCE(LENGTH(m.toolRounds), 0)), 0)')
            ->andWhere('m.conversation = :conversation')
            ->andWhere('m.error = false')
            ->setParameter('conversation', $conversation);

        if ($afterId > 0) {
            $qb->andWhere('m.id > :afterId')->setParameter('afterId', $afterId);
        }

        return (int) $qb->getQuery()->getSingleScalarResult();
    }

    public function sumContentLengthAfterId(Conversation $conversation, int $afterId): int
    {
        $qb = $this->createQueryBuilder('m')
            ->select('COALESCE(SUM(LENGTH(m.content)), 0)')
            ->andWhere('m.conversation = :conversation')
            ->andWhere('m.error = false')
            ->setParameter('conversation', $conversation);

        if ($afterId > 0) {
            $qb->andWhere('m.id > :afterId')->setParameter('afterId', $afterId);
        }

        return (int) $qb->getQuery()->getSingleScalarResult();
    }

    /**
     * The first message of a conversation that holds the words, for the extract a search shows.
     */
    public function findFirstMatching(Conversation $conversation, string $query): ?ChatMessage
    {
        return $this->createQueryBuilder('m')
            ->andWhere('m.conversation = :conversation')
            ->andWhere('m.error = false')
            // DQL only accepts a literal after ESCAPE, never a bound parameter
            ->andWhere("LOWER(m.content) LIKE :q ESCAPE '!'")
            ->orderBy('m.id', \SortDirection::Ascending)
            ->setMaxResults(1)
            ->setParameter('conversation', $conversation)
            ->setParameter('q', LikePattern::contains($query))
            ->getQuery()
            ->getOneOrNullResult();
    }

    /**
     * @return list<ChatMessage>
     */
    public function findNonErrorAfterId(Conversation $conversation, int $afterId): array
    {
        $qb = $this->createQueryBuilder('m')
            ->andWhere('m.conversation = :conversation')
            ->andWhere('m.error = false')
            ->orderBy('m.createdAt', \SortDirection::Ascending)
            ->addOrderBy('m.id', \SortDirection::Ascending)
            ->setParameter('conversation', $conversation);

        if ($afterId > 0) {
            $qb->andWhere('m.id > :afterId')->setParameter('afterId', $afterId);
        }

        return $qb->getQuery()->getResult();
    }

    /**
     * error rows are included so error bubbles survive a page reload. $beforeId pages backwards
     * (ids are global but monotonic, so "older than this row" holds within a conversation).
     *
     * @return list<ChatMessage>
     */
    public function findRecentForDisplay(Conversation $conversation, int $limit = 200, ?int $beforeId = null): array
    {
        $qb = $this->createQueryBuilder('m')
            ->andWhere('m.conversation = :conversation')
            ->andWhere("m.role IN ('user', 'assistant')")
            ->setParameter('conversation', $conversation)
            ->orderBy('m.id', \SortDirection::Descending)
            ->setMaxResults($limit);

        if (null !== $beforeId) {
            $qb->andWhere('m.id < :before')->setParameter('before', $beforeId);
        }

        $rows = $qb->getQuery()->getResult();

        return array_reverse($rows);
    }

    /**
     * The newest error row written in a conversation since a moment: what a failed scheduled run left behind.
     */
    public function findLatestErrorSince(Conversation $conversation, \DateTimeImmutable $since): ?ChatMessage
    {
        return $this->createQueryBuilder('m')
            ->andWhere('m.conversation = :conversation')
            ->andWhere('m.error = true')
            ->andWhere('m.createdAt >= :since')
            ->setParameter('conversation', $conversation)
            ->setParameter('since', $since)
            ->orderBy('m.id', \SortDirection::Descending)
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();
    }

    public function findLastUserMessage(Conversation $conversation): ?ChatMessage
    {
        return $this->createQueryBuilder('m')
            ->andWhere('m.conversation = :conversation')
            ->andWhere('m.role = :role')
            ->setParameter('conversation', $conversation)
            ->setParameter('role', 'user')
            ->orderBy('m.id', \SortDirection::Descending)
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();
    }

    /**
     * The highest message id in this conversation below $beforeId.
     *
     * Exists because chat_message ids are global, not per-conversation: rewinding a watermark to
     * $beforeId - 1 would land on some other conversation's row, or on nothing.
     */
    public function findLastIdBefore(Conversation $conversation, int $beforeId): ?int
    {
        $id = $this->createQueryBuilder('m')
            ->select('m.id')
            ->andWhere('m.conversation = :conversation')
            ->andWhere('m.id < :beforeId')
            ->setParameter('conversation', $conversation)
            ->setParameter('beforeId', $beforeId)
            ->orderBy('m.id', \SortDirection::Descending)
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();

        return null === $id ? null : (int) $id['id'];
    }

    /**
     * @return list<ChatMessage>
     */
    public function findResponsesAfter(Conversation $conversation, int $afterId): array
    {
        return $this->createQueryBuilder('m')
            ->andWhere('m.conversation = :conversation')
            ->andWhere('m.role = :role')
            ->andWhere('m.id > :afterId')
            ->setParameter('conversation', $conversation)
            ->setParameter('role', 'assistant')
            ->setParameter('afterId', $afterId)
            ->orderBy('m.id', \SortDirection::Ascending)
            ->getQuery()
            ->getResult();
    }

    public function findLastRole(Conversation $conversation): ?string
    {
        /** @var array{role: string}|null $row */
        $row = $this->createQueryBuilder('m')
            ->select('m.role')
            ->andWhere('m.conversation = :conversation')
            ->setParameter('conversation', $conversation)
            ->orderBy('m.id', \SortDirection::Descending)
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();

        return $row['role'] ?? null;
    }

    /**
     * Among these conversations, the ones whose last message is the user's: a turn is waiting
     * for its answer (same rule as the detail's `awaiting_reply`).
     *
     * @param list<int> $conversationIds
     *
     * @return list<int>
     */
    public function findAwaitingReplyIds(array $conversationIds): array
    {
        if ([] === $conversationIds) {
            return [];
        }

        /** @var list<array{id: int|string}> $rows */
        $rows = $this->getEntityManager()->createQuery(
            'SELECT IDENTITY(m.conversation) AS id FROM '.ChatMessage::class.' m
             WHERE IDENTITY(m.conversation) IN (:ids) AND m.role = :role
               AND m.id = (SELECT MAX(l.id) FROM '.ChatMessage::class.' l WHERE l.conversation = m.conversation)',
        )
            ->setParameter('ids', $conversationIds)
            ->setParameter('role', 'user')
            ->getArrayResult();

        return array_map(static fn (array $row): int => (int) $row['id'], $rows);
    }
}

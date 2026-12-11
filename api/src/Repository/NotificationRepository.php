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
use App\Entity\Notification;
use App\Entity\User;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\QueryBuilder;
use Doctrine\Persistence\ManagerRegistry;

/**
 * The read marks are targeted UPDATEs, like ConversationRepository::persistReadMark(): they run next to
 * unrelated managed entities and must not flush them.
 *
 * @extends ServiceEntityRepository<Notification>
 */
class NotificationRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Notification::class);
    }

    /**
     * @return list<Notification> newest first
     */
    public function findPage(User $owner, bool $unreadOnly, ?int $before, int $limit): array
    {
        $qb = $this->createQueryBuilder('n')
            ->leftJoin('n.conversation', 'c')
            ->addSelect('c')
            ->andWhere('n.owner = :owner')
            ->setParameter('owner', $owner)
            ->orderBy('n.id', 'DESC')
            ->setMaxResults($limit);

        if ($unreadOnly) {
            $qb->andWhere('n.readAt IS NULL');
        }

        if (null !== $before) {
            $qb->andWhere('n.id < :before')->setParameter('before', $before);
        }

        return array_values($qb->getQuery()->getResult());
    }

    public function countUnreadByOwner(User $owner): int
    {
        return (int) $this->createQueryBuilder('n')
            ->select('COUNT(n.id)')
            ->andWhere('n.owner = :owner')
            ->andWhere('n.readAt IS NULL')
            ->setParameter('owner', $owner)
            ->getQuery()
            ->getSingleScalarResult();
    }

    /**
     * @return list<Conversation> the conversations the owner's unread notifications point at
     */
    public function findConversationsOfUnread(User $owner): array
    {
        $unread = $this->createQueryBuilder('n')
            ->select('IDENTITY(n.conversation)')
            ->andWhere('n.owner = :owner')
            ->andWhere('n.readAt IS NULL');

        // a subquery rather than DISTINCT: PostgreSQL cannot compare the json columns of a conversation
        return array_values($this->getEntityManager()->createQueryBuilder()
            ->select('c')
            ->from(Conversation::class, 'c')
            ->andWhere('c.id IN ('.$unread->getDQL().')')
            ->setParameter('owner', $owner)
            ->getQuery()
            ->getResult());
    }

    // each mark answers how many rows it changed: an event is only worth publishing when one did
    public function markRead(Notification $notification): int
    {
        return $this->markUnread()->andWhere('n.id = :id')->setParameter('id', $notification->getId())->getQuery()->execute();
    }

    public function markAllRead(User $owner): int
    {
        return $this->markUnread()->andWhere('n.owner = :owner')->setParameter('owner', $owner)->getQuery()->execute();
    }

    public function markReadForConversation(Conversation $conversation): int
    {
        return $this->markUnread()->andWhere('n.conversation = :conversation')->setParameter('conversation', $conversation)->getQuery()->execute();
    }

    public function deleteOlderThan(\DateTimeImmutable $threshold): int
    {
        return $this->createQueryBuilder('n')
            ->delete()
            ->andWhere('n.createdAt < :threshold')
            ->setParameter('threshold', $threshold, Types::DATETIME_IMMUTABLE)
            ->getQuery()
            ->execute();
    }

    private function markUnread(): QueryBuilder
    {
        return $this->createQueryBuilder('n')
            ->update()
            ->set('n.readAt', ':now')
            ->andWhere('n.readAt IS NULL')
            ->setParameter('now', new \DateTimeImmutable(), Types::DATETIME_IMMUTABLE);
    }
}

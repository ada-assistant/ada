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
use App\Entity\Memory;
use App\Entity\User;
use App\Enum\MemorySource;
use App\Enum\PrivacyLevel;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * $levels never carries a default: a caller must name what it is allowed to read (or, for the
 * nightly maintenance pass, which single partition it is processing), and the typing refuses a
 * call that forgets to. Filtering happens in SQL.
 *
 * @extends ServiceEntityRepository<Memory>
 */
class MemoryRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Memory::class);
    }

    /**
     * @param non-empty-list<PrivacyLevel> $levels
     * @param \DateTimeImmutable|null      $asOf   when set, souvenirs created after it are
     *                                             ignored — see App\Memory\UserMemoryProvider for
     *                                             why a conversation reads a frozen set
     *
     * @return list<Memory>
     */
    public function findByOwner(User $owner, array $levels, ?int $limit = null, ?\DateTimeImmutable $asOf = null): array
    {
        $qb = $this->createQueryBuilder('m')
            ->andWhere('m.owner = :owner')
            ->andWhere('m.privacy IN (:levels)')
            ->setParameter('owner', $owner)
            ->setParameter('levels', array_map(static fn (PrivacyLevel $l): string => $l->value, $levels))
            // newest first, so a capped read keeps the most recent souvenirs. Ordered on createdAt
            // rather than updatedAt: touching a souvenir would otherwise reshuffle the whole set,
            // and the prompt section built from it is only stable if this order is.
            ->orderBy('m.createdAt', \SortDirection::Descending)
            ->addOrderBy('m.id', \SortDirection::Descending);

        if (null !== $asOf) {
            $qb->andWhere('m.createdAt <= :asOf')->setParameter('asOf', $asOf);
        }

        if (null !== $limit && $limit > 0) {
            $qb->setMaxResults($limit);
        }

        return $qb->getQuery()->getResult();
    }

    /**
     * What the assistant already saved during a conversation and the nightly pass has not filed yet.
     *
     * @return list<Memory>
     */
    public function findSavedInConversation(Conversation $conversation): array
    {
        return $this->createQueryBuilder('m')
            ->andWhere('m.conversation = :conversation')
            ->andWhere('m.source = :source')
            ->setParameter('conversation', $conversation)
            ->setParameter('source', MemorySource::SAVED->value)
            ->orderBy('m.id', \SortDirection::Ascending)
            ->getQuery()
            ->getResult();
    }

    /**
     * @param non-empty-list<PrivacyLevel> $levels
     */
    public function countByOwner(User $owner, array $levels, ?\DateTimeImmutable $asOf = null): int
    {
        $qb = $this->createQueryBuilder('m')
            ->select('COUNT(m.id)')
            ->andWhere('m.owner = :owner')
            ->andWhere('m.privacy IN (:levels)')
            ->setParameter('owner', $owner)
            ->setParameter('levels', array_map(static fn (PrivacyLevel $l): string => $l->value, $levels));

        if (null !== $asOf) {
            $qb->andWhere('m.createdAt <= :asOf')->setParameter('asOf', $asOf);
        }

        return (int) $qb->getQuery()->getSingleScalarResult();
    }

    /**
     * Oldest first — the reverse of findByOwner(), because the consolidation drains the inbox in
     * arrival order: what has been waiting longest goes into a theme first.
     *
     * @param non-empty-list<PrivacyLevel> $levels
     *
     * @return list<Memory>
     */
    public function findOldestByOwner(User $owner, array $levels, int $limit): array
    {
        $qb = $this->createQueryBuilder('m')
            ->andWhere('m.owner = :owner')
            ->andWhere('m.privacy IN (:levels)')
            ->setParameter('owner', $owner)
            ->setParameter('levels', array_map(static fn (PrivacyLevel $l): string => $l->value, $levels))
            ->orderBy('m.createdAt', \SortDirection::Ascending)
            ->addOrderBy('m.id', \SortDirection::Ascending);

        if ($limit > 0) {
            $qb->setMaxResults($limit);
        }

        return $qb->getQuery()->getResult();
    }

    /**
     * @param list<int> $ids
     */
    public function deleteByIds(array $ids): void
    {
        if ([] === $ids) {
            return;
        }

        $this->createQueryBuilder('m')
            ->delete()
            ->where('m.id IN (:ids)')
            ->setParameter('ids', $ids)
            ->getQuery()
            ->execute();
    }

    /**
     * Empties the owner's inbox — for `ada:memory:reset`.
     */
    public function deleteByOwner(User $owner): int
    {
        return (int) $this->createQueryBuilder('m')
            ->delete()
            ->where('m.owner = :owner')
            ->setParameter('owner', $owner)
            ->getQuery()
            ->execute();
    }
}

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

use App\Entity\MemoryFact;
use App\Entity\MemoryTheme;
use App\Entity\User;
use App\Enum\PrivacyLevel;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * $levels never carries a default on any method here: a caller must name what it is allowed to
 * read, and PHP's typing refuses a call that forgets to. Filtering happens in SQL — never fetch
 * everything and filter in PHP, or a caching layer downstream could ship the wrong rows verbatim.
 *
 * @extends ServiceEntityRepository<MemoryFact>
 */
class MemoryFactRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, MemoryFact::class);
    }

    /**
     * All readable facts for an owner, joined to their theme, oldest theme first then oldest fact
     * first — the render order UserMemoryProvider groups back into per-theme blocks.
     *
     * @param non-empty-list<PrivacyLevel> $levels
     *
     * @return list<MemoryFact>
     */
    public function findByOwner(User $owner, array $levels, ?\DateTimeImmutable $asOf = null): array
    {
        $qb = $this->createQueryBuilder('f')
            ->innerJoin('f.theme', 't')
            ->addSelect('t')
            ->andWhere('t.owner = :owner')
            ->andWhere('f.privacy IN (:levels)')
            ->setParameter('owner', $owner)
            ->setParameter('levels', array_map(static fn (PrivacyLevel $l): string => $l->value, $levels))
            ->orderBy('t.createdAt', \SortDirection::Ascending)
            ->addOrderBy('t.id', \SortDirection::Ascending)
            ->addOrderBy('f.createdAt', \SortDirection::Ascending)
            ->addOrderBy('f.id', \SortDirection::Ascending);

        if (null !== $asOf) {
            // the theme itself must also predate the freeze point — a theme born tonight must not
            // appear in a conversation opened yesterday, same rule as MemoryThemeRepository
            $qb->andWhere('t.createdAt <= :asOf')->andWhere('f.createdAt <= :asOf')->setParameter('asOf', $asOf);
        }

        return $qb->getQuery()->getResult();
    }

    /**
     * @param non-empty-list<PrivacyLevel> $levels
     *
     * @return list<MemoryFact> oldest first
     */
    public function findByTheme(MemoryTheme $theme, array $levels): array
    {
        return $this->createQueryBuilder('f')
            ->andWhere('f.theme = :theme')
            ->andWhere('f.privacy IN (:levels)')
            ->setParameter('theme', $theme)
            ->setParameter('levels', array_map(static fn (PrivacyLevel $l): string => $l->value, $levels))
            ->orderBy('f.createdAt', \SortDirection::Ascending)
            ->addOrderBy('f.id', \SortDirection::Ascending)
            ->getQuery()
            ->getResult();
    }

    /**
     * @param non-empty-list<PrivacyLevel> $levels
     */
    public function countByOwner(User $owner, array $levels, ?\DateTimeImmutable $asOf = null): int
    {
        $qb = $this->createQueryBuilder('f')
            ->select('COUNT(f.id)')
            ->innerJoin('f.theme', 't')
            ->andWhere('t.owner = :owner')
            ->andWhere('f.privacy IN (:levels)')
            ->setParameter('owner', $owner)
            ->setParameter('levels', array_map(static fn (PrivacyLevel $l): string => $l->value, $levels));

        if (null !== $asOf) {
            $qb->andWhere('t.createdAt <= :asOf')->andWhere('f.createdAt <= :asOf')->setParameter('asOf', $asOf);
        }

        return (int) $qb->getQuery()->getSingleScalarResult();
    }

    /**
     * The owner's facts the model was never asked a subject for, oldest first: what one pass of
     * subject labelling works through.
     *
     * @return list<MemoryFact>
     */
    public function findWithoutSubjectByOwner(User $owner, int $limit): array
    {
        return $this->createQueryBuilder('f')
            ->innerJoin('f.theme', 't')
            ->addSelect('t')
            ->andWhere('t.owner = :owner')
            ->andWhere('f.aboutKnown = false')
            ->setParameter('owner', $owner)
            ->orderBy('f.createdAt', \SortDirection::Ascending)
            ->addOrderBy('f.id', \SortDirection::Ascending)
            ->setMaxResults($limit)
            ->getQuery()
            ->getResult();
    }

    /**
     * The subjects the owner's facts already carry, the most frequent first: what the model is told to
     * reuse, so one thing keeps one spelling.
     *
     * @return list<string>
     */
    public function findKnownSubjects(User $owner, int $limit): array
    {
        $rows = $this->createQueryBuilder('f')
            ->select('f.about AS about', 'COUNT(f.id) AS uses')
            ->innerJoin('f.theme', 't')
            ->andWhere('t.owner = :owner')
            ->andWhere('f.about IS NOT NULL')
            ->setParameter('owner', $owner)
            ->groupBy('f.about')
            ->orderBy('uses', \SortDirection::Descending)
            ->addOrderBy('f.about', \SortDirection::Ascending)
            ->setMaxResults($limit)
            ->getQuery()
            ->getArrayResult();

        return array_values(array_map(static fn (array $row): string => (string) $row['about'], $rows));
    }

    /**
     * @param list<int> $ids
     */
    public function deleteByIds(array $ids): void
    {
        if ([] === $ids) {
            return;
        }

        $this->createQueryBuilder('f')
            ->delete()
            ->where('f.id IN (:ids)')
            ->setParameter('ids', $ids)
            ->getQuery()
            ->execute();
    }
}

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
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<MemoryTheme>
 */
class MemoryThemeRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, MemoryTheme::class);
    }

    /**
     * Oldest first, and never alphabetically: a new theme has to land at the end of the rendered
     * block instead of shifting everything below it. Same reason UserMemoryProvider reverses its
     * souvenir list.
     *
     * @param \DateTimeImmutable|null $asOf when set, themes created after it are ignored — a theme
     *                                      born tonight must not appear in a conversation opened
     *                                      yesterday
     *
     * @return list<MemoryTheme>
     */
    public function findByOwner(User $owner, ?\DateTimeImmutable $asOf = null): array
    {
        $qb = $this->createQueryBuilder('t')
            ->andWhere('t.owner = :owner')
            ->setParameter('owner', $owner)
            ->orderBy('t.createdAt', \SortDirection::Ascending)
            ->addOrderBy('t.id', \SortDirection::Ascending);

        if (null !== $asOf) {
            $qb->andWhere('t.createdAt <= :asOf')->setParameter('asOf', $asOf);
        }

        return $qb->getQuery()->getResult();
    }

    /**
     * Case-insensitive, because the unique constraint is exact: "Work" and "work" would otherwise
     * coexist and the rendered block would carry the same facts twice.
     */
    public function findOneByOwnerAndName(User $owner, string $name): ?MemoryTheme
    {
        return $this->createQueryBuilder('t')
            ->andWhere('t.owner = :owner')
            ->andWhere('LOWER(t.name) = LOWER(:name)')
            ->setParameter('owner', $owner)
            ->setParameter('name', $name)
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();
    }

    public function countByOwner(User $owner): int
    {
        return (int) $this->createQueryBuilder('t')
            ->select('COUNT(t.id)')
            ->andWhere('t.owner = :owner')
            ->setParameter('owner', $owner)
            ->getQuery()
            ->getSingleScalarResult();
    }

    /**
     * Every theme of the owner with its facts — for `ada:memory:reset`. The facts go first, by
     * query, so nothing depends on the database cascading the foreign key.
     *
     * @return int themes deleted
     */
    public function deleteByOwner(User $owner): int
    {
        $this->getEntityManager()->createQuery('DELETE FROM '.MemoryFact::class.' f WHERE f.theme IN (SELECT t.id FROM '.MemoryTheme::class.' t WHERE t.owner = :owner)')
            ->setParameter('owner', $owner)
            ->execute();

        return (int) $this->createQueryBuilder('t')
            ->delete()
            ->where('t.owner = :owner')
            ->setParameter('owner', $owner)
            ->getQuery()
            ->execute();
    }
}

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

use App\Entity\MemoryFactArchive;
use App\Entity\User;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<MemoryFactArchive>
 */
class MemoryFactArchiveRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, MemoryFactArchive::class);
    }

    /**
     * @return list<MemoryFactArchive> the newest first
     */
    public function findByTheme(User $owner, string $themeName): array
    {
        return $this->createQueryBuilder('a')
            ->andWhere('a.owner = :owner')
            ->andWhere('a.themeName = :name')
            ->setParameter('owner', $owner)
            ->setParameter('name', $themeName)
            ->orderBy('a.archivedAt', \SortDirection::Descending)
            ->addOrderBy('a.id', \SortDirection::Descending)
            ->getQuery()
            ->getResult();
    }

    /**
     * @return array<string, int> archived facts by theme name
     */
    public function countByTheme(User $owner): array
    {
        $counts = [];

        /** @var list<array{themeName: string, total: int|string}> $rows */
        $rows = $this->createQueryBuilder('a')
            ->select('a.themeName AS themeName', 'COUNT(a.id) AS total')
            ->andWhere('a.owner = :owner')
            ->setParameter('owner', $owner)
            ->groupBy('a.themeName')
            ->getQuery()
            ->getArrayResult();

        foreach ($rows as $row) {
            $counts[$row['themeName']] = (int) $row['total'];
        }

        return $counts;
    }

    /**
     * @return list<MemoryFactArchive>
     */
    public function findOlderThan(\DateTimeImmutable $cutoff, int $limit): array
    {
        return $this->createQueryBuilder('a')
            ->andWhere('a.archivedAt < :cutoff')
            ->setParameter('cutoff', $cutoff)
            ->orderBy('a.id', \SortDirection::Ascending)
            ->setMaxResults($limit)
            ->getQuery()
            ->getResult();
    }

    public function lastId(User $owner): int
    {
        return (int) $this->createQueryBuilder('a')
            ->select('MAX(a.id)')
            ->andWhere('a.owner = :owner')
            ->setParameter('owner', $owner)
            ->getQuery()
            ->getSingleScalarResult();
    }

    /**
     * @return list<MemoryFactArchive> oldest first
     */
    public function findAfterId(User $owner, int $id): array
    {
        return $this->createQueryBuilder('a')
            ->andWhere('a.owner = :owner')
            ->andWhere('a.id > :id')
            ->setParameter('owner', $owner)
            ->setParameter('id', $id)
            ->orderBy('a.id', \SortDirection::Ascending)
            ->getQuery()
            ->getResult();
    }
}

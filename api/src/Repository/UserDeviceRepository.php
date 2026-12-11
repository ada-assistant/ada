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

use App\Entity\User;
use App\Entity\UserDevice;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<UserDevice>
 */
class UserDeviceRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, UserDevice::class);
    }

    /**
     * @return list<UserDevice>
     */
    public function findByOwner(User $owner): array
    {
        return $this->createQueryBuilder('d')
            ->andWhere('d.user = :owner')
            ->setParameter('owner', $owner)
            // a device never seen goes last on every engine (PostgreSQL would sort its NULL first)
            ->addSelect('CASE WHEN d.lastSeenAt IS NULL THEN 1 ELSE 0 END AS HIDDEN neverSeen')
            ->orderBy('neverSeen', \SortDirection::Ascending)
            ->addOrderBy('d.lastSeenAt', \SortDirection::Descending)
            ->addOrderBy('d.createdAt', \SortDirection::Descending)
            ->getQuery()
            ->getResult();
    }

    public function findOneByTokenHash(string $tokenHash): ?UserDevice
    {
        return $this->findOneBy(['tokenHash' => $tokenHash]);
    }

    public function slugExistsForUser(User $user, string $slug): bool
    {
        $count = $this->createQueryBuilder('d')
            ->select('COUNT(d.id)')
            ->andWhere('d.user = :owner')
            ->andWhere('d.slug = :slug')
            ->setParameter('owner', $user)
            ->setParameter('slug', $slug)
            ->getQuery()
            ->getSingleScalarResult();

        return (int) $count > 0;
    }
}

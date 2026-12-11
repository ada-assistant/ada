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
use App\Entity\DeviceSession;
use App\Entity\UserDevice;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;
use Symfony\Component\Uid\Uuid;

/**
 * @extends ServiceEntityRepository<DeviceSession>
 */
class DeviceSessionRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, DeviceSession::class);
    }

    public function findOneByDeviceAndPublicId(UserDevice $device, Uuid $publicId): ?DeviceSession
    {
        return $this->findOneBy(['device' => $device, 'publicId' => $publicId]);
    }

    public function countAlive(UserDevice $device, \DateTimeImmutable $since): int
    {
        return (int) $this->createQueryBuilder('s')
            ->select('COUNT(s.id)')
            ->andWhere('s.device = :device')
            ->andWhere('s.lastSeenAt >= :since')
            ->setParameter('device', $device)
            ->setParameter('since', $since)
            ->getQuery()
            ->getSingleScalarResult();
    }

    // a session no process has touched for that long cannot come back; the conversations bound to it
    // are released first, since a bulk DELETE does not go through the ORM's own SET NULL
    public function purgeStale(UserDevice $device, \DateTimeImmutable $before): void
    {
        $em = $this->getEntityManager();
        $stale = $this->createQueryBuilder('s')
            ->select('s.id')
            ->andWhere('s.device = :device')
            ->andWhere('s.lastSeenAt < :before')
            ->setParameter('device', $device)
            ->setParameter('before', $before)
            ->getQuery()
            ->getSingleColumnResult();
        if ([] === $stale) {
            return;
        }

        $em->createQueryBuilder()
            ->update(Conversation::class, 'c')
            ->set('c.deviceSession', 'NULL')
            ->andWhere('IDENTITY(c.deviceSession) IN (:ids)')
            ->setParameter('ids', $stale)
            ->getQuery()
            ->execute();
        $em->createQueryBuilder()
            ->delete(DeviceSession::class, 's')
            ->andWhere('s.id IN (:ids)')
            ->setParameter('ids', $stale)
            ->getQuery()
            ->execute();
    }
}

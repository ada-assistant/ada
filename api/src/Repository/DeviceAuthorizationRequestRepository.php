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

use App\Entity\DeviceAuthorizationRequest;
use App\Enum\DeviceAuthorizationStatus;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<DeviceAuthorizationRequest>
 */
class DeviceAuthorizationRequestRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, DeviceAuthorizationRequest::class);
    }

    public function findOneByDeviceCodeHash(string $deviceCodeHash): ?DeviceAuthorizationRequest
    {
        return $this->findOneBy(['deviceCodeHash' => $deviceCodeHash]);
    }

    public function findPendingByNormalizedUserCode(string $userCode, \DateTimeImmutable $now): ?DeviceAuthorizationRequest
    {
        return $this->createQueryBuilder('r')
            ->andWhere('r.userCode = :userCode')
            ->andWhere('r.status = :status')
            ->andWhere('r.expiresAt > :now')
            ->setParameter('userCode', $userCode)
            ->setParameter('status', DeviceAuthorizationStatus::PENDING)
            ->setParameter('now', $now)
            ->orderBy('r.createdAt', \SortDirection::Descending)
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();
    }

    // keeps device_authorization_request from growing forever — every ada login attempt, even
    // an abandoned one, leaves a row; run daily by DeviceAuthorizationCleanupSchedule
    public function deleteExpiredOlderThan(\DateTimeImmutable $threshold): int
    {
        return $this->createQueryBuilder('r')
            ->delete()
            ->andWhere('r.expiresAt < :threshold')
            ->setParameter('threshold', $threshold)
            ->getQuery()
            ->execute();
    }
}

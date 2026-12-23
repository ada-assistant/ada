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
use App\Entity\UserTokenUsage;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<UserTokenUsage>
 */
class UserTokenUsageRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, UserTokenUsage::class);
    }

    public function findOneByUser(User $user): ?UserTokenUsage
    {
        return $this->findOneBy(['user' => $user]);
    }

    /** atomic UPDATE avoids the read-modify-write race between concurrent workers */
    public function incrementTokens(int $userId, int $promptTokens, int $completionTokens): void
    {
        $this->getEntityManager()
            ->createQuery(
                'UPDATE App\Entity\UserTokenUsage u
                 SET u.inputTokens = u.inputTokens + :p, u.outputTokens = u.outputTokens + :c
                 WHERE u.user = :uid',
            )
            ->setParameter('p', $promptTokens)
            ->setParameter('c', $completionTokens)
            ->setParameter('uid', $userId)
            ->execute();
    }

    /** true for exactly one caller per account and period */
    public function claimAlert(int $userId, string $period): bool
    {
        return 0 < $this->getEntityManager()
            ->createQuery(
                'UPDATE App\Entity\UserTokenUsage u
                 SET u.alertedPeriodKey = :period
                 WHERE u.user = :uid AND (u.alertedPeriodKey IS NULL OR u.alertedPeriodKey <> :period)',
            )
            ->setParameter('period', $period)
            ->setParameter('uid', $userId)
            ->execute();
    }

    /** no-op when the user has no usage row yet */
    public function resetTokens(int $userId): void
    {
        $this->getEntityManager()
            ->createQuery(
                'UPDATE App\Entity\UserTokenUsage u
                 SET u.inputTokens = 0, u.outputTokens = 0, u.alertedPeriodKey = NULL
                 WHERE u.user = :uid',
            )
            ->setParameter('uid', $userId)
            ->execute();
    }
}

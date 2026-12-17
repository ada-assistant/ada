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
use App\Entity\UserPushSubscription;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<UserPushSubscription>
 */
class UserPushSubscriptionRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, UserPushSubscription::class);
    }

    /**
     * @return list<UserPushSubscription>
     */
    public function findByUser(User $user): array
    {
        return $this->createQueryBuilder('s')
            ->where('s.user = :user')
            ->setParameter('user', $user)
            ->orderBy('s.createdAt', \SortDirection::Descending)
            ->getQuery()
            ->getResult();
    }

    /** upsert by endpoint: updates the user's existing row in place, else inserts */
    public function save(UserPushSubscription $subscription): void
    {
        $existing = $this->findOneBy(['endpoint' => $subscription->getEndpoint()]);

        // knowing an endpoint is not owning it: somebody else's row is never rewritten
        if (null !== $existing && $existing->getUser() !== $subscription->getUser()) {
            return;
        }

        if (null !== $existing) {
            $existing
                ->setP256dh($subscription->getP256dh())
                ->setAuth($subscription->getAuth())
                ->setContentEncodings($subscription->getContentEncodings())
                ->setUserAgent($subscription->getUserAgent());
        } else {
            $this->getEntityManager()->persist($subscription);
        }

        $this->getEntityManager()->flush();
    }

    /** returns the number of refusals in a row, this one included (0 when the endpoint is unknown) */
    public function recordRejection(string $endpoint): int
    {
        $connection = $this->getEntityManager()->getConnection();
        $connection->executeStatement('UPDATE user_push_subscription SET rejection_count = rejection_count + 1 WHERE endpoint = :endpoint', ['endpoint' => $endpoint]);

        return (int) $connection->fetchOne('SELECT rejection_count FROM user_push_subscription WHERE endpoint = :endpoint', ['endpoint' => $endpoint]);
    }

    public function clearRejections(string $endpoint): void
    {
        $this->getEntityManager()->getConnection()->executeStatement(
            'UPDATE user_push_subscription SET rejection_count = 0 WHERE endpoint = :endpoint AND rejection_count > 0',
            ['endpoint' => $endpoint],
        );
    }

    // with an owner, a subscription that belongs to someone else is left alone: an endpoint is
    // not proof of ownership for a user-facing unsubscribe
    public function removeByEndpoint(string $endpoint, ?User $owner = null): void
    {
        $subscription = $this->findOneBy(['endpoint' => $endpoint] + (null === $owner ? [] : ['user' => $owner]));
        if (null === $subscription) {
            return;
        }

        $this->getEntityManager()->remove($subscription);
        $this->getEntityManager()->flush();
    }
}

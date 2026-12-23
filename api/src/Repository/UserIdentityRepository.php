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
use App\Entity\UserIdentity;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<UserIdentity>
 */
class UserIdentityRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, UserIdentity::class);
    }

    public function findOneBySubject(string $provider, string $subject): ?UserIdentity
    {
        return $this->findOneBy(['provider' => $provider, 'subject' => $subject]);
    }

    // the identities of a provider that never recorded who vouched for them: it is the issuer they were made under
    public function pinIssuer(string $provider, string $issuer): void
    {
        $this->getEntityManager()->getConnection()->executeStatement('UPDATE user_identity SET issuer = ? WHERE provider = ? AND issuer IS NULL', [mb_substr($issuer, 0, 255), $provider]);
    }

    /**
     * @return list<UserIdentity>
     */
    public function findAllForUser(User $user): array
    {
        return $this->findBy(['user' => $user], ['createdAt' => 'ASC', 'id' => 'ASC']);
    }
}

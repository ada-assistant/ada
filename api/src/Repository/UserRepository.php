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
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;
use Symfony\Bridge\Doctrine\Security\User\UserLoaderInterface;
use Symfony\Component\Security\Core\Exception\UnsupportedUserException;
use Symfony\Component\Security\Core\User\PasswordAuthenticatedUserInterface;
use Symfony\Component\Security\Core\User\PasswordUpgraderInterface;
use Symfony\Component\Security\Core\User\UserInterface;

/**
 * @extends ServiceEntityRepository<User>
 */
class UserRepository extends ServiceEntityRepository implements PasswordUpgraderInterface, UserLoaderInterface
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, User::class);
    }

    public function findOneByEmail(string $email): ?User
    {
        return $this->findOneBy(['email' => mb_strtolower($email)]);
    }

    public function loadUserByIdentifier(string $identifier): ?UserInterface
    {
        return $this->findOneByEmail($identifier);
    }

    public function upgradePassword(PasswordAuthenticatedUserInterface $user, string $newHashedPassword): void
    {
        if (!$user instanceof User) {
            throw new UnsupportedUserException(\sprintf('Instances of "%s" are not supported.', $user::class));
        }

        $user->setPassword($newHashedPassword);
        $this->getEntityManager()->flush();
    }

    /**
     * scalar ids for large-batch iteration — avoids the toIterable()+clear() cursor-corruption hazard.
     *
     * @return list<int>
     */
    public function findAllIds(): array
    {
        return array_map(
            static fn (array $row): int => (int) $row['id'],
            $this->createQueryBuilder('u')->select('u.id')->getQuery()->getScalarResult(),
        );
    }

    /**
     * Targeted UPDATE: a flush of the entity would re-stamp what the pass has no business touching.
     */
    public function markDreamed(int $userId, \DateTimeImmutable $at): void
    {
        $this->createQueryBuilder('u')
            ->update()
            ->set('u.lastDreamAt', ':at')
            ->where('u.id = :id')
            ->setParameter('at', $at)
            ->setParameter('id', $userId)
            ->getQuery()
            ->execute();
    }

    /**
     * @return list<User>
     */
    public function findAllOrderedByCreatedAt(): array
    {
        return $this->createQueryBuilder('u')
            ->orderBy('u.createdAt', \SortDirection::Descending)
            ->getQuery()
            ->getResult();
    }
}

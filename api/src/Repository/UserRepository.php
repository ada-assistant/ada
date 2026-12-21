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
use Doctrine\DBAL\ParameterType;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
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
     * The administrators who can still sign in. `roles` is a json column, which PostgreSQL cannot
     * search: every account is read as scalars and filtered here, an instance has few of them.
     *
     * @param bool $lock holds the rows until the transaction ends (PostgreSQL; SQLite locks the whole file)
     *
     * @return list<int>
     */
    public function findActiveAdminIds(bool $lock = false): array
    {
        $connection = $this->getEntityManager()->getConnection();
        $sql = 'SELECT id, roles FROM "user" WHERE is_blocked = :blocked ORDER BY id';
        if ($lock && $connection->getDatabasePlatform() instanceof PostgreSQLPlatform) {
            $sql .= ' FOR UPDATE';
        }

        $ids = [];
        foreach ($connection->fetchAllAssociative($sql, ['blocked' => false], ['blocked' => ParameterType::BOOLEAN]) as $row) {
            $roles = json_decode((string) $row['roles'], true);
            if (\is_array($roles) && \in_array(User::ROLE_ADMIN, $roles, true)) {
                $ids[] = (int) $row['id'];
            }
        }

        return $ids;
    }

    /**
     * @param 'recent'|'name'|'email' $sort
     *
     * @return list<User>
     */
    public function search(string $search, string $sort): array
    {
        $query = $this->createQueryBuilder('u');

        if ('' !== $needle = mb_strtolower(trim($search))) {
            $query
                ->andWhere("u.email LIKE :needle ESCAPE '!' OR LOWER(COALESCE(u.firstName, '')) LIKE :needle ESCAPE '!' OR LOWER(COALESCE(u.lastName, '')) LIKE :needle ESCAPE '!'")
                ->setParameter('needle', '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $needle).'%');
        }

        match ($sort) {
            // an account without a name is filed under its address, so no NULL reaches the sort
            'name' => $query->addSelect('LOWER(COALESCE(u.lastName, u.firstName, u.email)) AS HIDDEN nameSort')->orderBy('nameSort')->addOrderBy('u.email'),
            'email' => $query->orderBy('u.email'),
            default => $query->orderBy('u.createdAt', \SortDirection::Descending)->addOrderBy('u.id', \SortDirection::Descending),
        };

        return $query->getQuery()->getResult();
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

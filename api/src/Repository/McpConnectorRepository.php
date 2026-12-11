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

use App\Doctrine\Type\EncryptedStringType;
use App\Entity\McpConnector;
use App\Entity\User;
use App\Repository\Trait\SyncStatePersistenceTrait;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\LockMode;
use Doctrine\DBAL\Types\Types;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<McpConnector>
 */
class McpConnectorRepository extends ServiceEntityRepository
{
    use SyncStatePersistenceTrait;

    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, McpConnector::class);
    }

    /**
     * @return list<McpConnector>
     */
    public function findByOwner(User $owner): array
    {
        return $this->createQueryBuilder('c')
            ->andWhere('c.owner = :owner')
            ->setParameter('owner', $owner)
            ->orderBy('c.createdAt', \SortDirection::Ascending)
            ->getQuery()
            ->getResult();
    }

    /**
     * @return list<McpConnector> the owner's connectors the model may use, in a stable order
     */
    public function findUsableByOwner(User $owner): array
    {
        return array_values(array_filter(
            $this->createQueryBuilder('c')
                ->andWhere('c.owner = :owner')
                ->andWhere('c.toolsSnapshot IS NOT NULL')
                ->setParameter('owner', $owner)
                ->orderBy('c.slug', \SortDirection::Ascending)
                ->getQuery()
                ->getResult(),
            static fn (McpConnector $connector): bool => $connector->isUsable(),
        ));
    }

    public function slugExistsForUser(User $owner, string $slug): bool
    {
        return null !== $this->findOneBy(['owner' => $owner, 'slug' => $slug]);
    }

    /**
     * Reads the stored tokens under a row lock (inside the caller's transaction), bypassing the
     * identity map: the whole point is to see what another process just wrote.
     *
     * @return array{access: ?string, refresh: ?string, expires_at: ?\DateTimeImmutable}|null
     */
    public function lockTokens(int $id): ?array
    {
        $row = $this->createQueryBuilder('c')
            ->select('c.accessToken AS access', 'c.refreshToken AS refresh', 'c.tokenExpiresAt AS expires_at')
            ->andWhere('c.id = :id')
            ->setParameter('id', $id)
            ->getQuery()
            ->setLockMode(LockMode::PESSIMISTIC_WRITE)
            ->getOneOrNullResult();

        return $row;
    }

    // a targeted UPDATE: the entity may be mid-request elsewhere, so no flush rewrites it
    public function persistTokens(int $id, ?string $access, ?string $refresh, ?\DateTimeImmutable $expiresAt): void
    {
        $this->createQueryBuilder('c')
            ->update()
            ->set('c.accessToken', ':access')
            ->set('c.refreshToken', ':refresh')
            ->set('c.tokenExpiresAt', ':expires')
            ->where('c.id = :id')
            ->setParameter('access', $access, EncryptedStringType::NAME)
            ->setParameter('refresh', $refresh, EncryptedStringType::NAME)
            ->setParameter('expires', $expiresAt, Types::DATETIME_IMMUTABLE)
            ->setParameter('id', $id)
            ->getQuery()
            ->execute();
    }
}

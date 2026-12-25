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

use App\Entity\KnownBrowser;
use App\Entity\User;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\Persistence\ManagerRegistry;

/**
 * Only targeted queries: they run in the middle of a sign-in, which must not flush what else the unit of work holds.
 *
 * @extends ServiceEntityRepository<KnownBrowser>
 */
class KnownBrowserRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, KnownBrowser::class);
    }

    // true for the one sign-in that is the account's first, whatever happens to its rows afterwards
    public function claimFirstSignIn(User $owner, \DateTimeImmutable $now): bool
    {
        $updated = $this->getEntityManager()->getConnection()->executeStatement(
            'UPDATE "user" SET first_signed_in_at = ? WHERE id = ? AND first_signed_in_at IS NULL',
            [$now, $owner->getId()],
            [Types::DATETIME_IMMUTABLE, Types::INTEGER],
        );

        return $updated > 0;
    }

    // a token this instance handed out, to whatever account
    public function isIssued(string $tokenHash): bool
    {
        return false !== $this->getEntityManager()->getConnection()->fetchOne('SELECT 1 FROM known_browser WHERE token_hash = ? LIMIT 1', [$tokenHash]);
    }

    // false when this browser was never seen by the account
    public function touch(User $owner, string $tokenHash, \DateTimeImmutable $now, ?string $userAgent): bool
    {
        $updated = $this->getEntityManager()->getConnection()->executeStatement(
            'UPDATE known_browser SET last_seen_at = ?, user_agent = ? WHERE owner_id = ? AND token_hash = ?',
            [$now, $userAgent, $owner->getId(), $tokenHash],
            [Types::DATETIME_IMMUTABLE, Types::STRING, Types::INTEGER, Types::STRING],
        );

        return $updated > 0;
    }

    public function add(User $owner, string $tokenHash, \DateTimeImmutable $now, ?string $userAgent): void
    {
        // two sign-ins of one browser may race
        $this->getEntityManager()->getConnection()->executeStatement(
            'INSERT INTO known_browser (owner_id, token_hash, first_seen_at, last_seen_at, user_agent) VALUES (?, ?, ?, ?, ?) ON CONFLICT (owner_id, token_hash) DO NOTHING',
            [$owner->getId(), $tokenHash, $now, $now, $userAgent],
            [Types::INTEGER, Types::STRING, Types::DATETIME_IMMUTABLE, Types::DATETIME_IMMUTABLE, Types::STRING],
        );
    }

    public function remove(User $owner, string $tokenHash): void
    {
        $this->getEntityManager()->getConnection()->executeStatement('DELETE FROM known_browser WHERE owner_id = ? AND token_hash = ?', [$owner->getId(), $tokenHash]);
    }

    public function forget(User $owner, ?string $exceptTokenHash): void
    {
        $connection = $this->getEntityManager()->getConnection();
        // two statements, not one with `? IS NULL`: PostgreSQL cannot tell the type of a parameter it is only asked that about
        if (null === $exceptTokenHash) {
            $connection->executeStatement('DELETE FROM known_browser WHERE owner_id = ?', [$owner->getId()]);

            return;
        }

        $connection->executeStatement('DELETE FROM known_browser WHERE owner_id = ? AND token_hash <> ?', [$owner->getId(), $exceptTokenHash]);
    }

    public function deleteNotSeenSince(\DateTimeImmutable $threshold): int
    {
        return (int) $this->getEntityManager()->getConnection()->executeStatement(
            'DELETE FROM known_browser WHERE last_seen_at < ?',
            [$threshold],
            [Types::DATETIME_IMMUTABLE],
        );
    }
}

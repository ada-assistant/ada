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
use App\Entity\WebSession;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * Every write but the insert is a targeted query: the callers run on any request, a GET included,
 * and must not flush whatever else the unit of work holds.
 *
 * @extends ServiceEntityRepository<WebSession>
 */
class WebSessionRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, WebSession::class);
    }

    public function findOneByKeyHash(string $keyHash): ?WebSession
    {
        return $this->findOneBy(['keyHash' => $keyHash]);
    }

    /**
     * The sessions that can still be used: seen since `$idleSince`, or brought back by a remember-me cookie.
     *
     * @return list<WebSession>
     */
    public function findLiveByOwner(User $owner, \DateTimeImmutable $idleSince): array
    {
        return $this->createQueryBuilder('s')
            ->andWhere('s.owner = :owner')
            ->andWhere('s.rememberMeSeries IS NOT NULL OR s.lastSeenAt >= :idleSince')
            ->setParameter('owner', $owner)
            ->setParameter('idleSince', $idleSince)
            ->orderBy('s.lastSeenAt', \SortDirection::Descending)
            ->getQuery()
            ->getResult();
    }

    /**
     * @return list<WebSession>
     */
    public function findByOwner(User $owner): array
    {
        return $this->findBy(['owner' => $owner]);
    }

    public function touch(WebSession $session, \DateTimeImmutable $now): void
    {
        $this->createQueryBuilder('s')
            ->update()
            ->set('s.lastSeenAt', ':now')
            ->where('s.id = :id')
            ->setParameter('now', $now)
            ->setParameter('id', $session->getId())
            ->getQuery()
            ->execute();
    }

    /**
     * @param list<int> $ids
     */
    public function deleteByIds(array $ids): void
    {
        if ([] === $ids) {
            return;
        }

        $this->createQueryBuilder('s')
            ->delete()
            ->where('s.id IN (:ids)')
            ->setParameter('ids', $ids)
            ->getQuery()
            ->execute();
    }

    /**
     * Drops what no browser can come back to: a session without a remember-me cookie idle since
     * `$idleSince`, and any session older than the cookie's own lifetime.
     */
    public function purgeDead(User $owner, \DateTimeImmutable $idleSince, \DateTimeImmutable $rememberedSince): void
    {
        $this->createQueryBuilder('s')
            ->delete()
            ->where('s.owner = :owner')
            ->andWhere('(s.rememberMeSeries IS NULL AND s.lastSeenAt < :idleSince) OR s.lastSeenAt < :rememberedSince')
            ->setParameter('owner', $owner)
            ->setParameter('idleSince', $idleSince)
            ->setParameter('rememberedSince', $rememberedSince)
            ->getQuery()
            ->execute();
    }
}

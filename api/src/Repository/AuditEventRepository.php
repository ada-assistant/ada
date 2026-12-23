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

use App\Entity\AuditEvent;
use App\Entity\User;
use App\Enum\AuditAction;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\QueryBuilder;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<AuditEvent>
 */
class AuditEventRepository extends ServiceEntityRepository
{
    private const int PURGE_BATCH = 1000;

    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, AuditEvent::class);
    }

    /**
     * The whole journal, for an administrator.
     *
     * @return list<AuditEvent> newest first
     */
    public function findPage(AuditFilter $filter, ?int $before, int $limit): array
    {
        $qb = $this->page($before, $limit);

        if (null !== $filter->action) {
            $qb->andWhere('e.action = :action')->setParameter('action', $filter->action);
        }
        if (null !== $filter->family) {
            $qb->andWhere('e.action IN (:actions)')->setParameter('actions', AuditAction::ofFamily($filter->family));
        }
        if (null !== $filter->outcome) {
            $qb->andWhere('e.outcome = :outcome')->setParameter('outcome', $filter->outcome);
        }
        if (null !== $filter->from) {
            $qb->andWhere('e.occurredAt >= :from')->setParameter('from', $filter->from, Types::DATETIME_IMMUTABLE);
        }
        if (null !== $filter->until) {
            $qb->andWhere('e.occurredAt < :until')->setParameter('until', $filter->until, Types::DATETIME_IMMUTABLE);
        }
        if (null !== $filter->user) {
            // "!" rather than a backslash: its meaning inside a literal differs between databases
            $like = '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], mb_strtolower($filter->user)).'%';
            // the label of anything but an account is a name its owner chose, which the journal does not show either
            $qb->andWhere("LOWER(e.actorLabel) LIKE :user ESCAPE '!' OR LOWER(s.email) LIKE :user ESCAPE '!' OR (e.targetType = 'user' AND LOWER(e.targetLabel) LIKE :user ESCAPE '!')")
                ->setParameter('user', $like);
        }

        return array_values($qb->getQuery()->getResult());
    }

    /**
     * What concerns one account: its own acts, and what others did to it. What it did as an
     * administrator to others is not its own security activity.
     *
     * @return list<AuditEvent> newest first
     */
    public function findSecurityPage(User $user, ?int $before, int $limit): array
    {
        $own = array_values(array_filter(AuditAction::cases(), static fn (AuditAction $action) => !\in_array($action->family(), ['admin', 'tool'], true)));
        $done = array_values(array_filter(AuditAction::cases(), static fn (AuditAction $action) => 'tool' !== $action->family()));

        return array_values($this->page($before, $limit)
            ->andWhere('(e.actor = :user AND e.action IN (:own)) OR (e.subject = :user AND e.action IN (:done))')
            ->setParameter('user', $user)
            ->setParameter('own', $own)
            ->setParameter('done', $done)
            ->getQuery()
            ->getResult());
    }

    // the only removal there is
    public function deleteOlderThan(\DateTimeImmutable $threshold): int
    {
        $connection = $this->getEntityManager()->getConnection();
        $removed = 0;
        do {
            $ids = $connection->fetchFirstColumn('SELECT id FROM audit_event WHERE occurred_at < ? ORDER BY id LIMIT '.self::PURGE_BATCH, [$threshold], [Types::DATETIME_IMMUTABLE]);
            if ([] !== $ids) {
                $removed += (int) $connection->executeStatement('DELETE FROM audit_event WHERE id IN (?)', [$ids], [ArrayParameterType::INTEGER]);
            }
        } while (self::PURGE_BATCH === \count($ids));

        return $removed;
    }

    private function page(?int $before, int $limit): QueryBuilder
    {
        $qb = $this->createQueryBuilder('e')
            ->leftJoin('e.subject', 's')
            ->addSelect('s')
            ->orderBy('e.id', 'DESC')
            ->setMaxResults($limit);

        if (null !== $before) {
            $qb->andWhere('e.id < :before')->setParameter('before', $before);
        }

        return $qb;
    }
}

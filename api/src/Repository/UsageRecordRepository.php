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

use App\Entity\UsageRecord;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\Query\QueryBuilder;
use Doctrine\Persistence\ManagerRegistry;

/**
 * The reads of the usage history, in DBAL: sums, never entities.
 *
 * @extends ServiceEntityRepository<UsageRecord>
 */
class UsageRecordRepository extends ServiceEntityRepository
{
    private const string SUMS = 'SUM(u.input_tokens) AS input_tokens, SUM(u.output_tokens) AS output_tokens, '
        .'SUM(u.cached_input_tokens) AS cached_input_tokens, SUM(u.weighted_input_tokens) AS weighted_input_tokens, '
        .'SUM(u.weighted_output_tokens) AS weighted_output_tokens, SUM(u.units) AS units, SUM(u.cost_micros) AS cost_micros';

    // what may be grouped on: the columns come from here, never from a request
    private const array GROUPS = [
        // the instance's own lines and those of deleted accounts both have no account
        'user' => ['u.user_id', 'CASE WHEN u.instance_key IS NULL THEN 0 ELSE 1 END AS instance'],
        'model' => ['u.model'],
        'tier' => ['u.tier'],
        'source' => ['u.source'],
        'day' => ['u.day'],
        'history' => ['u.day', 'u.tier', 'u.model'],
    ];

    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, UsageRecord::class);
    }

    /**
     * @param 'user'|'model'|'tier'|'source'|'day'|'history' $group
     *
     * @return list<array<string, int|string|null>>
     */
    public function sum(string $group, \DateTimeImmutable $from, \DateTimeImmutable $to, ?int $userId = null): array
    {
        $columns = self::GROUPS[$group];
        $query = $this->between($from, $to, $userId)->select(...[...$columns, self::SUMS]);
        // PostgreSQL groups on the expression, not on its alias
        $query->groupBy(...array_map(static fn (string $column): string => explode(' AS ', $column)[0], $columns));

        return $query->executeQuery()->fetchAllAssociative();
    }

    /**
     * Every line of the period with its account's address, one at a time: an export must not hold them all.
     *
     * @return iterable<array<string, int|string|null>>
     */
    public function lines(\DateTimeImmutable $from, \DateTimeImmutable $to): iterable
    {
        return $this->between($from, $to, null)
            ->select('u.day', 'a.email', 'u.instance_key', 'u.source', 'u.tier', 'u.model', 'u.input_tokens', 'u.output_tokens', 'u.cached_input_tokens', 'u.weighted_input_tokens', 'u.weighted_output_tokens', 'u.units', 'u.cost_micros')
            ->leftJoin('u', $this->getEntityManager()->getConnection()->quoteSingleIdentifier('user'), 'a', 'a.id = u.user_id')
            ->orderBy('u.day')
            ->addOrderBy('u.id')
            ->executeQuery()
            ->iterateAssociative();
    }

    public function deleteBefore(\DateTimeImmutable $day): int
    {
        return (int) $this->getEntityManager()->getConnection()->executeStatement('DELETE FROM usage_record WHERE day < :day', ['day' => $day->format('Y-m-d')]);
    }

    private function between(\DateTimeImmutable $from, \DateTimeImmutable $to, ?int $userId): QueryBuilder
    {
        $query = $this->getEntityManager()->getConnection()->createQueryBuilder()
            ->from('usage_record', 'u')
            ->where('u.day >= :from')
            ->andWhere('u.day <= :to')
            ->setParameter('from', $from->format('Y-m-d'))
            ->setParameter('to', $to->format('Y-m-d'));

        if (null !== $userId) {
            $query->andWhere('u.user_id = :user')->setParameter('user', $userId);
        }

        return $query;
    }
}

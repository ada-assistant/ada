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

use App\Entity\ChatDelivery;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<ChatDelivery>
 */
class ChatDeliveryRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, ChatDelivery::class);
    }

    /**
     * Takes a delivery for the calling worker: true for exactly one of several concurrent callers.
     *
     * One statement, so the primary key settles the race and nothing is left to catch (a failed
     * INSERT would abort a PostgreSQL transaction). A row older than `$staleAfter` seconds is taken
     * over instead: an id may come back (a restored dump, a recreated queue table), and a mark that
     * outlived any run that could still be holding the message must not reject a new one.
     * Raw DBAL, and no catch: a database that cannot answer must stop the turn rather than let it
     * run unguarded.
     */
    public function claim(string $deliveryId, \DateTimeImmutable $now, int $staleAfter): bool
    {
        $taken = $this->getEntityManager()->getConnection()->executeStatement(
            <<<'SQL'
                INSERT INTO chat_delivery (delivery_id, claimed_at) VALUES (:id, :now)
                ON CONFLICT (delivery_id) DO UPDATE SET claimed_at = excluded.claimed_at
                WHERE chat_delivery.claimed_at < :cutoff
                SQL,
            ['id' => hash('xxh128', $deliveryId), 'now' => $now, 'cutoff' => $now->modify(\sprintf('-%d seconds', $staleAfter))],
            ['now' => Types::DATETIME_IMMUTABLE, 'cutoff' => Types::DATETIME_IMMUTABLE],
        );

        return $taken > 0;
    }

    // run daily by the same purge as device_rpc_call
    public function deleteOlderThan(\DateTimeImmutable $threshold): int
    {
        return (int) $this->getEntityManager()->getConnection()->executeStatement(
            'DELETE FROM chat_delivery WHERE claimed_at < :threshold',
            ['threshold' => $threshold],
            ['threshold' => Types::DATETIME_IMMUTABLE],
        );
    }
}

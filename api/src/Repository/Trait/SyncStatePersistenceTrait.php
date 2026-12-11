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

namespace App\Repository\Trait;

/** @phpstan-require-extends \Doctrine\ORM\EntityRepository */
trait SyncStatePersistenceTrait
{
    // a targeted UPDATE: the entity stays clean, so no flush rewrites it nor re-stamps updatedAt
    public function persistSyncState(int $id, \DateTimeImmutable $at, ?string $error, ?int $itemCount): void
    {
        $query = $this->createQueryBuilder('e')
            ->update()
            ->set('e.lastCheckedAt', ':at')
            ->set('e.lastError', ':error')
            ->where('e.id = :id')
            ->setParameter('at', $at)
            ->setParameter('error', $error)
            ->setParameter('id', $id);

        if (null !== $itemCount) {
            $query->set('e.itemCount', ':count')->setParameter('count', $itemCount);
        }

        $query->getQuery()->execute();
    }
}

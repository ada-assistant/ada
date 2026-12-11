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

namespace App\Memory;

use Psr\Cache\CacheItemPoolInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * "This user's memory is being processed right now", so the 3 a.m. cron and a manual backlog run
 * (`ada:memory:maintenance --until-done`) never extract the same conversations at once. Best
 * effort by design — cache.app is the one store shared by every container here, and it has no
 * atomic add — and the TTL frees a claim whose process died.
 */
final readonly class MemoryMaintenanceGuard
{
    private const int TTL_SECONDS = 3_600;

    public function __construct(
        #[Autowire(service: 'cache.app')]
        private CacheItemPoolInterface $cache,
    ) {
    }

    public function claim(int $userId): bool
    {
        $item = $this->cache->getItem($this->key($userId));

        if ($item->isHit()) {
            return false;
        }

        $item->set(true);
        $item->expiresAfter(self::TTL_SECONDS);
        $this->cache->save($item);

        return true;
    }

    public function release(int $userId): void
    {
        $this->cache->deleteItem($this->key($userId));
    }

    private function key(int $userId): string
    {
        return 'memory.maintenance.'.$userId;
    }
}

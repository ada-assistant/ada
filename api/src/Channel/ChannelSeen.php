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

namespace App\Channel;

use Psr\Cache\CacheItemPoolInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Platforms deliver an event again whenever they doubt it arrived (a retried webhook, a gateway
 * catching up after a cut): what was handled once is remembered for a day.
 */
final readonly class ChannelSeen
{
    private const int TTL_SECONDS = 86400;

    public function __construct(
        #[Autowire(service: 'cache.app')]
        private CacheItemPoolInterface $cache,
    ) {
    }

    public function has(InboundEvent $event): bool
    {
        return $this->cache->hasItem($this->key($event));
    }

    public function mark(InboundEvent $event): void
    {
        $item = $this->cache->getItem($this->key($event));
        $item->set(true);
        $item->expiresAfter(self::TTL_SECONDS);
        $this->cache->save($item);
    }

    private function key(InboundEvent $event): string
    {
        return 'channel.seen.'.hash('xxh128', $event->channel.'|'.$event->dedupeKey);
    }
}

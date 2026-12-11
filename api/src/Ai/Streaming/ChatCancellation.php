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

namespace App\Ai\Streaming;

use Psr\Cache\CacheItemPoolInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Cross-process "stop" signal for an in-flight chat turn: the web request (PHP-FPM, via
 * `POST /api/web/conversations/{uuid}/stop`) sets it, the Messenger worker streaming the response polls it
 * (see AssistantStreamer::stream()). Backed by cache.app — the only store shared between the
 * `php` and `worker-chat` containers here (filesystem adapter, common bind mount; no Redis or
 * symfony/lock in this stack) — same pattern as ScheduledTaskSchedule/MemoryMaintenanceSchedule.
 */
final readonly class ChatCancellation
{
    private const int TTL_SECONDS = 600;

    public function __construct(
        #[Autowire(service: 'cache.app')]
        private CacheItemPoolInterface $cache,
    ) {
    }

    public function request(int $conversationId): void
    {
        $item = $this->cache->getItem($this->key($conversationId));
        $item->set(true);
        $item->expiresAfter(self::TTL_SECONDS);
        $this->cache->save($item);
    }

    public function isRequested(int $conversationId): bool
    {
        $item = $this->cache->getItem($this->key($conversationId));

        return $item->isHit() && true === $item->get();
    }

    public function clear(int $conversationId): void
    {
        $this->cache->deleteItem($this->key($conversationId));
    }

    private function key(int $conversationId): string
    {
        return 'chat.cancel.'.$conversationId;
    }
}

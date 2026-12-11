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

namespace App\Ai\Debug;

use Psr\Cache\CacheItemPoolInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * The previous turn's fingerprint, per conversation, so the next one can say what moved. Backed
 * by cache.app for the same reason App\Ai\Streaming\ChatCancellation is: the only store both the
 * `php` and `worker-chat` containers share. Purely diagnostic — losing an entry costs one
 * un-attributed cache miss in the logs, nothing else.
 */
final readonly class PromptFingerprintStore
{
    private const int TTL_SECONDS = 30 * 86_400;

    public function __construct(
        #[Autowire(service: 'cache.app')]
        private CacheItemPoolInterface $cache,
    ) {
    }

    /**
     * Remembers $current for the next turn and returns what changed since the previous one —
     * empty on the very first turn, and whenever the prefix held.
     *
     * @return list<string>
     */
    public function compareAndRemember(int $conversationId, PromptFingerprint $current): array
    {
        $item = $this->cache->getItem($this->key($conversationId));
        $previous = $item->isHit() ? $item->get() : null;

        $item->set($current);
        $item->expiresAfter(self::TTL_SECONDS);
        $this->cache->save($item);

        return $previous instanceof PromptFingerprint ? $current->diff($previous) : [];
    }

    private function key(int $conversationId): string
    {
        return 'prompt_fingerprint.'.$conversationId;
    }
}

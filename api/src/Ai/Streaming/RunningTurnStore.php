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
 * The steps of the turn a worker is running, readable by the web process: the row that persists them
 * only exists once the turn is over, so a client reloading mid-turn would otherwise lose its trace.
 * cache.app is the store shared between the `php` and `worker-chat` containers, as for ChatCancellation.
 *
 * @phpstan-import-type Step from TurnStepCollector
 */
final readonly class RunningTurnStore
{
    // the chat transport's redelivery timeout: a turn cannot outlive it without being re-delivered
    private const int TTL_SECONDS = 1200;

    public function __construct(
        #[Autowire(service: 'cache.app')]
        private CacheItemPoolInterface $cache,
    ) {
    }

    /**
     * @param list<Step> $steps
     * @param ?int       $resumes the answer this turn goes on from and will replace (ApprovalResumption); kept by the later saves of the same stream
     */
    public function save(int $conversationId, string $streamId, array $steps, ?int $resumes = null): void
    {
        $item = $this->cache->getItem($this->key($conversationId));
        $known = $item->isHit() ? $item->get() : null;
        if (null === $resumes && \is_array($known) && $streamId === ($known['stream_id'] ?? null)) {
            $resumes = $known['resumes'] ?? null;
        }

        $item->set(['stream_id' => $streamId, 'steps' => $steps, 'resumes' => $resumes]);
        $item->expiresAfter(self::TTL_SECONDS);
        $this->cache->save($item);
    }

    /**
     * @return array{stream_id: string, steps: list<Step>, resumes?: ?int}|null
     */
    public function get(int $conversationId): ?array
    {
        $item = $this->cache->getItem($this->key($conversationId));

        return $item->isHit() ? $item->get() : null;
    }

    public function forget(int $conversationId): void
    {
        $this->cache->deleteItem($this->key($conversationId));
    }

    private function key(int $conversationId): string
    {
        return 'chat.running.'.$conversationId;
    }
}

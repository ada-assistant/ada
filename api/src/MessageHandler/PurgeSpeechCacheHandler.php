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

namespace App\MessageHandler;

use App\Media\SpeechCache;
use App\Message\PurgeSpeechCache;
use Psr\Log\LoggerInterface;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
final readonly class PurgeSpeechCacheHandler
{
    public function __construct(
        private SpeechCache $cache,
        private ClockInterface $clock,
        private LoggerInterface $logger,
    ) {
    }

    public function __invoke(PurgeSpeechCache $message): void
    {
        $removed = $this->cache->purge($this->clock->now()->getTimestamp());

        if ($removed > 0) {
            $this->logger->info('Purged answers read aloud.', ['count' => $removed]);
        }
    }
}

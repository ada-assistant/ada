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

use App\Message\PurgeOldKnownBrowsers;
use App\Repository\KnownBrowserRepository;
use Psr\Log\LoggerInterface;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
final readonly class PurgeOldKnownBrowsersHandler
{
    // what a browser's cookie lasts: one that was not seen since has lost it
    private const int COOKIE_DAYS = 400;

    public function __construct(
        private KnownBrowserRepository $browsers,
        private ClockInterface $clock,
        private LoggerInterface $logger,
    ) {
    }

    public function __invoke(PurgeOldKnownBrowsers $message): void
    {
        $removed = $this->browsers->deleteNotSeenSince($this->clock->now()->modify(\sprintf('-%d days', self::COOKIE_DAYS)));
        if ($removed > 0) {
            $this->logger->info('Purged old known browsers.', ['count' => $removed]);
        }
    }
}

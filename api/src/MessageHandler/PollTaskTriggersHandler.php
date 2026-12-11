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

use App\Message\PollTaskTriggers;
use App\Schedule\Trigger\TriggerPoller;
use Psr\Log\LoggerInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
final readonly class PollTaskTriggersHandler
{
    public function __construct(
        private TriggerPoller $poller,
        private LoggerInterface $logger,
    ) {
    }

    public function __invoke(PollTaskTriggers $message): void
    {
        $started = $this->poller->poll(new \DateTimeImmutable());

        if ($started > 0) {
            $this->logger->info('Triggered tasks dispatched.', ['dispatched' => $started]);
        }
    }
}

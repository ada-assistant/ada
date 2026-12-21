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

use App\Health\HeartbeatRepository;
use App\Message\PurgeStaleHeartbeats;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
final readonly class PurgeStaleHeartbeatsHandler
{
    // a worker that stopped without saying so (killed) leaves its row behind
    public const string RETENTION = '-1 hour';

    public function __construct(private HeartbeatRepository $heartbeats)
    {
    }

    public function __invoke(PurgeStaleHeartbeats $message): void
    {
        $this->heartbeats->deleteOlderThan(new \DateTimeImmutable(self::RETENTION));
    }
}

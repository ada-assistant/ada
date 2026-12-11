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

use App\Message\PurgeExpiredDeviceRpcCalls;
use App\Repository\ChatDeliveryRepository;
use App\Repository\DeviceRpcCallRepository;
use Psr\Log\LoggerInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

// keeps device_rpc_call from growing forever — every tool call an appareil makes leaves a row;
// chat_delivery (one row per chat job) rides the same daily run
#[AsMessageHandler]
final readonly class PurgeExpiredDeviceRpcCallsHandler
{
    public function __construct(
        private DeviceRpcCallRepository $rpcCalls,
        private ChatDeliveryRepository $deliveries,
        private LoggerInterface $logger,
    ) {
    }

    public function __invoke(PurgeExpiredDeviceRpcCalls $message): void
    {
        $threshold = (new \DateTimeImmutable())->modify('-7 days');
        $removed = $this->rpcCalls->deleteOlderThan($threshold);

        if ($removed > 0) {
            $this->logger->info('Purged old device RPC calls.', ['count' => $removed]);
        }

        $this->deliveries->deleteOlderThan((new \DateTimeImmutable())->modify('-1 day'));
    }
}

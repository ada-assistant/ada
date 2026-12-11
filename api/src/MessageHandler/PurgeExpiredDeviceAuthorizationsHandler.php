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

use App\Message\PurgeExpiredDeviceAuthorizations;
use App\Repository\DeviceAuthorizationRequestRepository;
use Psr\Log\LoggerInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

// keeps device_authorization_request from growing forever — every `ada login` attempt, including
// an abandoned one, leaves a row behind
#[AsMessageHandler]
final readonly class PurgeExpiredDeviceAuthorizationsHandler
{
    public function __construct(
        private DeviceAuthorizationRequestRepository $requests,
        private LoggerInterface $logger,
    ) {
    }

    public function __invoke(PurgeExpiredDeviceAuthorizations $message): void
    {
        $threshold = (new \DateTimeImmutable())->modify('-7 days');
        $removed = $this->requests->deleteExpiredOlderThan($threshold);

        if ($removed > 0) {
            $this->logger->info('Purged expired device authorization requests.', ['count' => $removed]);
        }
    }
}

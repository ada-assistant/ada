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

use App\Message\PurgeOldNotifications;
use App\Repository\NotificationRepository;
use Psr\Log\LoggerInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
final readonly class PurgeOldNotificationsHandler
{
    public const string RETENTION = '-90 days';

    public function __construct(
        private NotificationRepository $notifications,
        private LoggerInterface $logger,
    ) {
    }

    public function __invoke(PurgeOldNotifications $message): void
    {
        $removed = $this->notifications->deleteOlderThan(new \DateTimeImmutable(self::RETENTION));

        if ($removed > 0) {
            $this->logger->info('Purged old notifications.', ['count' => $removed]);
        }
    }
}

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

use App\Message\PurgeOldAuditEvents;
use App\Repository\AuditEventRepository;
use Psr\Log\LoggerInterface;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
final readonly class PurgeOldAuditEventsHandler
{
    private const int MIN_DAYS = 30;

    public function __construct(
        private AuditEventRepository $events,
        private ClockInterface $clock,
        private LoggerInterface $logger,
        #[Autowire('%env(int:ada:ADA_AUDIT_RETENTION_DAYS)%')]
        private int $retentionDays,
    ) {
    }

    public function __invoke(PurgeOldAuditEvents $message): void
    {
        // a variable of the environment wins over the configuration and is checked by nobody
        $days = max(self::MIN_DAYS, $this->retentionDays);
        $removed = $this->events->deleteOlderThan($this->clock->now()->modify(\sprintf('-%d days', $days)));

        if ($removed > 0) {
            $this->logger->info('Purged old audit events.', ['count' => $removed]);
        }
    }
}

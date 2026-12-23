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

use App\Message\PurgeOldUsageRecords;
use App\Repository\UsageRecordRepository;
use Psr\Log\LoggerInterface;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
final readonly class PurgeOldUsageRecordsHandler
{
    private const int MIN_MONTHS = 3;

    public function __construct(
        private UsageRecordRepository $records,
        private ClockInterface $clock,
        private LoggerInterface $logger,
        #[Autowire('%env(int:ada:ADA_USAGE_RETENTION_MONTHS)%')]
        private int $retentionMonths,
    ) {
    }

    public function __invoke(PurgeOldUsageRecords $message): void
    {
        // a variable of the environment wins over the configuration and is checked by nobody
        $months = max(self::MIN_MONTHS, $this->retentionMonths);
        // whole months are kept: the oldest one must not shrink day after day
        $removed = $this->records->deleteBefore($this->clock->now()->modify('first day of this month')->modify(\sprintf('-%d months', $months)));

        if ($removed > 0) {
            $this->logger->info('Purged old usage records.', ['count' => $removed]);
        }
    }
}

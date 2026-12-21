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

namespace App\Health;

use Doctrine\DBAL\Connection;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Messenger\Failure\FailedMessageRepository;

/**
 * Counts in the queue table, never its contents: a message of the queue is a user's words, an e-mail with a reset
 * link, a webhook payload. Of a failed message only the class is read.
 */
class QueueStats
{
    private const int FAILED_SCANNED = 5000;

    public function __construct(
        private readonly Connection $connection,
        #[Autowire(service: 'messenger.failed_message_repository')]
        private readonly FailedMessageRepository $failed,
    ) {
    }

    /** @return array<string, int> messages waiting or being handled, by queue */
    public function depths(): array
    {
        if (!$this->tableExists()) {
            return [];
        }

        $depths = [];
        foreach ($this->connection->fetchAllAssociative('SELECT queue_name, COUNT(*) AS total FROM messenger_messages GROUP BY queue_name ORDER BY queue_name') as $row) {
            $depths[(string) $row['queue_name']] = (int) $row['total'];
        }

        return $depths;
    }

    /**
     * @return array<string, int> the messages of the failed queue, by short class name (the first FAILED_SCANNED)
     */
    public function failedByClass(): array
    {
        if (!$this->tableExists()) {
            return [];
        }

        // the class is in the signed body, not in the headers: the transport verifies and decodes it, only the class is kept
        $classes = [];
        foreach ($this->failed->all(limit: self::FAILED_SCANNED) as $envelope) {
            $short = (new \ReflectionClass($envelope->getMessage()))->getShortName();
            $classes[$short] = ($classes[$short] ?? 0) + 1;
        }
        ksort($classes);

        return $classes;
    }

    private function tableExists(): bool
    {
        return $this->connection->createSchemaManager()->tablesExist(['messenger_messages']);
    }
}

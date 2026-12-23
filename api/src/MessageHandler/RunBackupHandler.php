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

use App\Backup\BackupCreator;
use App\Message\RunBackup;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\Exception\UnrecoverableMessageHandlingException;

#[AsMessageHandler]
final readonly class RunBackupHandler
{
    public function __construct(
        private BackupCreator $creator,
        private LoggerInterface $logger,
        #[Autowire('%env(int:ada:ADA_BACKUP_KEEP)%')]
        private int $keep,
    ) {
    }

    public function __invoke(RunBackup $message): void
    {
        try {
            $this->creator->create($this->keep);
        } catch (\Throwable $e) {
            $this->logger->error('The scheduled backup failed.', ['exception' => $e]);

            // unrecoverable: no retry (it would dump the database again), but the failure reaches the worker, which
            // records it on job:RunBackup for ada:status, and the message waits in the failed queue
            throw new UnrecoverableMessageHandlingException('The scheduled backup failed.', 0, $e);
        }
    }
}

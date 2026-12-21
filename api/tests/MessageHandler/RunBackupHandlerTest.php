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

namespace App\Tests\MessageHandler;

use App\Backup\BackupCreator;
use App\Backup\BackupException;
use App\Message\RunBackup;
use App\MessageHandler\RunBackupHandler;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Symfony\Component\Messenger\Exception\UnrecoverableMessageHandlingException;

final class RunBackupHandlerTest extends TestCase
{
    public function testItCreatesABackupAndKeepsTheConfiguredNumberOfArchives(): void
    {
        $creator = $this->createMock(BackupCreator::class);
        $creator->expects($this->once())->method('create')->with(14);

        (new RunBackupHandler($creator, $this->createStub(LoggerInterface::class), 14))(new RunBackup());
    }

    public function testAFailureIsLoggedAsAnErrorAndIsNotRetried(): void
    {
        $creator = $this->createStub(BackupCreator::class);
        $creator->method('create')->willThrowException(new BackupException('pg_dump failed'));
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())->method('error')->with($this->stringContains('backup failed'), $this->callback(static fn (array $c): bool => $c['exception'] instanceof BackupException));

        // unrecoverable: a retry would dump the database again; the worker still sees the failure
        $this->expectException(UnrecoverableMessageHandlingException::class);

        (new RunBackupHandler($creator, $logger, 7))(new RunBackup());
    }

    public function testABackupAlreadyRunningIsNotAnError(): void
    {
        $creator = $this->createStub(BackupCreator::class);
        $creator->method('create')->willReturn(null);
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->never())->method('error');

        (new RunBackupHandler($creator, $logger, 7))(new RunBackup());
    }
}

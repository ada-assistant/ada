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

namespace App\Tests\EventListener;

use App\EventListener\WorkerConnectionLostListener;
use Doctrine\DBAL\Driver\Exception as DriverException;
use Doctrine\DBAL\Exception\ConnectionLost;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Event\ConsoleErrorEvent;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\NullOutput;
use Symfony\Component\Messenger\Exception\TransportException;

final class WorkerConnectionLostListenerTest extends TestCase
{
    public function testALostConnectionStopsAWorkerQuietly(): void
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('warning')->with(
            'A worker stops: the database connection was lost.',
            ['error_class' => ConnectionLost::class],
        );
        $event = $this->event('messenger:consume', new TransportException('driver', 0, $this->connectionLost()));

        (new WorkerConnectionLostListener($logger))($event);

        self::assertTrue($event->isPropagationStopped());
        self::assertSame(1, $event->getExitCode());
    }

    public function testAnotherCommandKeepsTheNormalReporting(): void
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::never())->method('warning');
        $event = $this->event('app:something', $this->connectionLost());

        (new WorkerConnectionLostListener($logger))($event);

        self::assertFalse($event->isPropagationStopped());
    }

    public function testAnotherFailureOfAWorkerKeepsTheNormalReporting(): void
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::never())->method('warning');
        $event = $this->event('messenger:consume', new \RuntimeException('a handler bug'));

        (new WorkerConnectionLostListener($logger))($event);

        self::assertFalse($event->isPropagationStopped());
    }

    private function event(string $command, \Throwable $error): ConsoleErrorEvent
    {
        return new ConsoleErrorEvent(new ArrayInput([]), new NullOutput(), $error, new Command($command));
    }

    private function connectionLost(): ConnectionLost
    {
        return new ConnectionLost(new class('server closed the connection unexpectedly') extends \Exception implements DriverException {
            public function getSQLState(): ?string
            {
                return null;
            }
        }, null);
    }
}

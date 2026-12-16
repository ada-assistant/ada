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

namespace App\EventListener;

use Doctrine\DBAL\Exception\ConnectionException;
use Psr\Log\LoggerInterface;
use Symfony\Component\Console\ConsoleEvents;
use Symfony\Component\Console\Event\ConsoleErrorEvent;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;

// a restarted database ends a worker with its connection: the container policy starts it again, so
// this is the expected way out and no incident. Above Sentry's console listener (-64) and the
// console's own error log (-128), the two lines that turned it into a fatal event; the exit code
// stays non-zero, which is what makes Docker restart the worker.
#[AsEventListener(event: ConsoleEvents::ERROR, priority: 0)]
final readonly class WorkerConnectionLostListener
{
    public function __construct(private LoggerInterface $logger)
    {
    }

    public function __invoke(ConsoleErrorEvent $event): void
    {
        if ('messenger:consume' !== $event->getCommand()?->getName()) {
            return;
        }

        for ($error = $event->getError(); null !== $error; $error = $error->getPrevious()) {
            if ($error instanceof ConnectionException) {
                $this->logger->warning('A worker stops: the database connection was lost.', ['error_class' => $error::class]);
                $event->stopPropagation();

                return;
            }
        }
    }
}

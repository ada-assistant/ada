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

namespace App\Command;

use App\Channel\ChannelRegistry;
use App\Channel\ChannelSupervisor;
use Psr\Cache\CacheItemPoolInterface;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Messenger\EventListener\StopWorkerOnRestartSignalListener;
use Symfony\Component\Process\Process;

#[AsCommand(
    name: 'ada:channels:run',
    description: 'Run everything the messaging apps need: one listener per platform that keeps a connection open, and the consumer of their queue',
)]
final readonly class ChannelsRunCommand
{
    public function __construct(
        private ChannelRegistry $registry,
        private ClockInterface $clock,
        private LoggerInterface $logger,
        #[Autowire('%kernel.project_dir%')]
        private string $projectDir,
        // where messenger:stop-workers, and a saved configuration, leave their signal
        #[Autowire(service: 'cache.messenger.restart_workers_signal')]
        private CacheItemPoolInterface $restartSignal,
    ) {
    }

    public function __invoke(SymfonyStyle $io): int
    {
        foreach ($this->registry->unknownNames() as $unknown) {
            $io->warning(\sprintf('"channels.%s" in the configuration names no platform this version knows.', $unknown));
        }

        $console = [\PHP_BINARY, $this->projectDir.'/bin/console'];
        $supervisor = new ChannelSupervisor(
            fn (array $command): Process => new Process($command, $this->projectDir, timeout: null),
            $this->clock,
            $this->logger,
        );
        // one consumer: the messages of a thread and the posts of an answer keep their order
        $supervisor->watch('queue', [...$console, 'messenger:consume', 'channels', '--time-limit=3600', '--memory-limit=256M']);
        foreach ($this->registry->gatewayNames() as $name) {
            $supervisor->watch($name, [...$console, 'ada:channels:listen', $name]);
        }

        $stop = false;
        if (\function_exists('pcntl_signal')) {
            pcntl_async_signals(true);
            foreach ([\SIGTERM, \SIGINT] as $signal) {
                pcntl_signal($signal, static function () use (&$stop): void {
                    $stop = true;
                });
            }
        }

        $io->writeln(\sprintf('Messaging apps: %s.', implode(', ', $this->registry->gatewayNames()) ?: 'none keeps a connection open'));

        $startedAt = microtime(true);
        $ticks = 0;

        while (!$stop) {
            $supervisor->tick(static function (string $name, string $output) use ($io): void {
                foreach (explode("\n", rtrim($output)) as $line) {
                    $io->writeln(\sprintf('[%s] %s', $name, $line));
                }
            });

            // which apps to listen to was read when this process started: a configuration saved since
            // asks for a restart, exactly as it does of the queue workers
            if (0 === ++$ticks % 10 && $this->restartRequestedSince($startedAt)) {
                $io->writeln('A restart was requested: stopping, the supervisor starts this again.');
                break;
            }
            usleep(500_000);
        }

        $supervisor->stop();

        return Command::SUCCESS;
    }

    private function restartRequestedSince(float $startedAt): bool
    {
        $signal = $this->restartSignal->getItem(StopWorkerOnRestartSignalListener::RESTART_REQUESTED_TIMESTAMP_KEY);

        return $signal->isHit() && $signal->get() > $startedAt;
    }
}

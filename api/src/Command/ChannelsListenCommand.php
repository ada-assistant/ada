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
use App\Channel\InboundEvent;
use App\Health\HeartbeatRepository;
use App\Message\ChannelInbound;
use Symfony\Component\Console\Attribute\Argument;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\Messenger\MessageBusInterface;

#[AsCommand(
    name: 'ada:channels:listen',
    description: 'Keep the connection to one messaging app open and queue what it says (started by ada:channels:run)',
)]
final readonly class ChannelsListenCommand
{
    public function __construct(
        private ChannelRegistry $registry,
        private MessageBusInterface $bus,
        private HeartbeatRepository $heartbeats,
    ) {
    }

    public function __invoke(
        SymfonyStyle $io,
        #[Argument(description: 'The platform, as named in the "channels" section of the configuration')]
        string $channel,
        #[Option(description: 'Seconds after which the process ends for its supervisor to start a fresh one')]
        int $timeLimit = 3600,
    ): int {
        $gateway = $this->registry->gateway($channel);
        if (null === $gateway) {
            $io->error(\sprintf('"%s" is not set up under "channels" in the configuration, or it keeps no connection open.', $channel));

            return Command::FAILURE;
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
        $deadline = time() + max(1, $timeLimit);
        $beat = $this->heartbeat(\sprintf('gateway:%s:%s', (string) gethostname(), $channel));

        // returning from the dispatch means the event is in the queue's table: only then may the gateway acknowledge it
        $gateway->listen(
            function (InboundEvent $event): void {
                $this->bus->dispatch(new ChannelInbound($event));
            },
            static function () use (&$stop, $deadline, $beat): bool {
                $beat();

                return $stop || time() >= $deadline;
            },
        );

        $beat(false);

        return Command::SUCCESS;
    }

    /**
     * What the stop check calls on every turn of the gateway's loop: a beat at most every 20 seconds, and with false
     * the removal of the row. A heartbeat that cannot be written never stops the listener.
     *
     * @return \Closure(bool=): void
     */
    private function heartbeat(string $name): \Closure
    {
        $last = 0;

        return function (bool $alive = true) use ($name, &$last): void {
            if ($alive && time() - $last < 20) {
                return;
            }
            $last = time();

            try {
                $alive ? $this->heartbeats->beat($name, new \DateTimeImmutable()) : $this->heartbeats->delete($name);
            } catch (\Throwable) {
            }
        };
    }
}

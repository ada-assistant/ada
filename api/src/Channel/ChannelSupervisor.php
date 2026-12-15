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

namespace App\Channel;

use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Process\Process;

/**
 * Keeps a set of processes running: one per gateway and the consumer of the `channels` queue. A
 * process that ends is started again, after a pause that doubles up to 30 s while it keeps dying
 * at once, so a platform that is down is not hammered and never takes the others with it.
 */
final class ChannelSupervisor
{
    private const int MAX_BACKOFF_SECONDS = 30;
    // a process that lived that long did its job: its next start is immediate again
    private const int HEALTHY_SECONDS = 60;

    /** @var array<string, array{command: list<string>, process: Process|null, startedAt: int, failures: int, retryAt: int}> */
    private array $children = [];

    /**
     * @param \Closure(list<string>): Process $spawn
     */
    public function __construct(
        private readonly \Closure $spawn,
        private readonly ClockInterface $clock,
        private readonly LoggerInterface $logger,
    ) {
    }

    /**
     * @param list<string> $command
     */
    public function watch(string $name, array $command): void
    {
        $this->children[$name] = ['command' => $command, 'process' => null, 'startedAt' => 0, 'failures' => 0, 'retryAt' => 0];
    }

    /**
     * One pass: starts what is due, notices what ended.
     *
     * @param (callable(string, string): void)|null $onOutput receives a child's name and what it printed
     */
    public function tick(?callable $onOutput = null): void
    {
        $now = $this->clock->now()->getTimestamp();

        foreach ($this->children as $name => $child) {
            $process = $child['process'];

            if (null !== $process) {
                $output = $process->getIncrementalOutput().$process->getIncrementalErrorOutput();
                if ('' !== $output && null !== $onOutput) {
                    $onOutput($name, $output);
                }

                if ($process->isRunning()) {
                    continue;
                }

                $failures = $now - $child['startedAt'] >= self::HEALTHY_SECONDS ? 0 : $child['failures'] + 1;
                $delay = 0 === $failures ? 0 : min(self::MAX_BACKOFF_SECONDS, 2 ** ($failures - 1));
                $this->logger->warning('A messaging process ended; it will be started again.', ['process' => $name, 'exit_code' => $process->getExitCode(), 'restart_in' => $delay]);
                $this->children[$name] = [...$child, 'process' => null, 'failures' => $failures, 'retryAt' => $now + $delay];
                $child = $this->children[$name];
            }

            if ($now >= $child['retryAt']) {
                $started = ($this->spawn)($child['command']);
                $started->start();
                $this->children[$name] = [...$child, 'process' => $started, 'startedAt' => $now];
            }
        }
    }

    public function stop(): void
    {
        foreach ($this->children as $name => $child) {
            $child['process']?->stop(10);
            $this->children[$name]['process'] = null;
        }
    }

    public function isRunning(string $name): bool
    {
        return true === ($this->children[$name]['process'] ?? null)?->isRunning();
    }
}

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

use App\Channel\ChannelRegistry;
use App\Channel\ChannelSettingsProvider;
use App\Messenger\ChatTurnRouter;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Types\Types;
use Doctrine\Migrations\DependencyFactory;
use Psr\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Contracts\Cache\CacheInterface;
use Symfony\Contracts\Cache\ItemInterface;

/**
 * Can this instance serve (ready), and is everything it needs running (full). The details are for the console and the
 * administrators: an anonymous caller of the endpoints only learns the verdict. The answer is kept five seconds, so a
 * caller that insists cannot turn the endpoint into a load on the database.
 */
class HealthChecker
{
    public const int CACHE_TTL = 5;
    public const int QUEUE_MAX_WAIT = 300;
    public const int JOB_MAX_AGE = 300;

    /** what `messenger:consume` is run on: one worker may serve several */
    private const array TRANSPORTS = ['chat', 'background', 'scheduler_tasks', 'scheduler_memory'];

    public function __construct(
        private readonly Connection $connection,
        #[Autowire(service: 'doctrine.migrations.dependency_factory')]
        private readonly DependencyFactory $migrations,
        private readonly HeartbeatRepository $heartbeats,
        private readonly ChannelRegistry $channels,
        private readonly ChannelSettingsProvider $channelSettings,
        #[Autowire(service: 'cache.app')]
        private readonly CacheInterface $cache,
        private readonly ClockInterface $clock,
    ) {
    }

    public function ready(): HealthReport
    {
        return $this->cached('ready', fn (): HealthReport => $this->computeReady());
    }

    public function full(): HealthReport
    {
        return $this->cached('full', function (): HealthReport {
            $ready = $this->computeReady();

            return $ready->ok() ? new HealthReport([...$ready->checks, ...$this->computeRunning()]) : $ready;
        });
    }

    /** @param callable(): HealthReport $compute */
    private function cached(string $key, callable $compute): HealthReport
    {
        return HealthReport::fromArray($this->cache->get('health.'.$key, static function (ItemInterface $item) use ($compute): array {
            $item->expiresAfter(self::CACHE_TTL);

            return $compute()->toArray();
        }));
    }

    private function computeReady(): HealthReport
    {
        $checks = [$this->probe('database', fn (): string => (1 === (int) $this->connection->fetchOne('SELECT 1')) ? '' : 'unexpected answer')];

        if (!$checks[0]->ok) {
            return new HealthReport($checks);
        }

        $checks[] = $this->probe('migrations', function (): string {
            $pending = $this->migrations->getMigrationStatusCalculator()->getNewMigrations()->count();

            return 0 === $pending ? '' : \sprintf('%d migration(s) not applied', $pending);
        });
        $checks[] = $this->probe('queue_table', fn (): string => $this->connection->createSchemaManager()->tablesExist(['messenger_messages']) ? '' : 'messenger_messages is missing');

        return new HealthReport($checks);
    }

    /** @return list<HealthCheck> */
    private function computeRunning(): array
    {
        $now = \DateTimeImmutable::createFromInterface($this->clock->now());
        $alive = array_values(array_filter($this->heartbeats->all(), static fn (HeartbeatRow $row): bool => $row->isAlive($now)));

        $checks = [];
        foreach ($this->expectedTransports() as $transport) {
            $found = false;
            foreach ($alive as $row) {
                $parts = $row->parts();
                $found = $found || (null !== $parts && 'worker' === $parts['kind'] && \in_array($transport, explode(',', $parts['detail']), true));
            }
            $checks[] = new HealthCheck('worker.'.$transport, $found, $found ? '' : 'no worker consumes '.$transport);
        }

        foreach ($this->channels->gatewayNames() as $name) {
            $found = [] !== array_filter($alive, static fn (HeartbeatRow $row): bool => ($parts = $row->parts()) && 'gateway' === $parts['kind'] && $name === $parts['detail']);
            $checks[] = new HealthCheck('gateway.'.$name, $found, $found ? '' : 'no listener holds the connection to '.$name);
        }

        $checks[] = $this->probe('queue.chat', function () use ($now): string {
            $wait = $this->oldestWaiting('chat', $now);

            return null === $wait || $wait < self::QUEUE_MAX_WAIT ? '' : \sprintf('the oldest message has waited %d s', $wait);
        });

        // no worker is expected for it (an installation may not run worker-cli), but a turn left waiting there is a fault
        $checks[] = $this->probe('queue.chat_cli', function () use ($now): string {
            $wait = $this->oldestWaiting(ChatTurnRouter::TERMINAL, $now);

            return null === $wait || $wait < self::QUEUE_MAX_WAIT ? '' : \sprintf('the oldest terminal turn has waited %d s: is worker-cli running?', $wait);
        });

        $job = null;
        foreach ($this->heartbeats->all() as $row) {
            if ('job:RunDueScheduledTasks' === $row->name) {
                $job = $row;
            }
        }
        $fresh = null !== $job && $now->getTimestamp() - $job->beatAt->getTimestamp() < self::JOB_MAX_AGE;
        $checks[] = new HealthCheck('job.RunDueScheduledTasks', $fresh, $fresh ? '' : 'the scheduled tasks have not been looked at for 5 minutes');

        return $checks;
    }

    /** @return list<string> */
    public function expectedTransports(): array
    {
        return [] === $this->channelSettings->all() ? self::TRANSPORTS : [...self::TRANSPORTS, 'channels'];
    }

    /** seconds the oldest message ready to be taken has been waiting, null when none is */
    public function oldestWaiting(string $queue, \DateTimeImmutable $now): ?int
    {
        $utc = new \DateTimeZone('UTC');
        $oldest = $this->connection->fetchOne(
            'SELECT MIN(available_at) FROM messenger_messages WHERE queue_name = :queue AND delivered_at IS NULL AND available_at <= :now',
            ['queue' => $queue, 'now' => $now->setTimezone($utc)],
            ['now' => Types::DATETIME_IMMUTABLE],
        );

        return \is_string($oldest) ? max(0, $now->getTimestamp() - (new \DateTimeImmutable($oldest, $utc))->getTimestamp()) : null;
    }

    /** @param callable(): string $check an empty string means fine, anything else says what is wrong */
    private function probe(string $name, callable $check): HealthCheck
    {
        try {
            $problem = $check();
        } catch (\Throwable $e) {
            // the class only: a message may carry a connection string
            return new HealthCheck($name, false, $e::class);
        }

        return new HealthCheck($name, '' === $problem, $problem);
    }
}

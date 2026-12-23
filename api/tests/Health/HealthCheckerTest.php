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

namespace App\Tests\Health;

use App\Channel\ChannelRegistry;
use App\Channel\ChannelSettingsProvider;
use App\Health\HealthChecker;
use App\Health\HealthReport;
use App\Health\HeartbeatRepository;
use App\Tests\Double\StaticConfigStore;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Clock\Clock;
use Zenstruck\Foundry\Attribute\ResetDatabase;

#[ResetDatabase]
final class HealthCheckerTest extends KernelTestCase
{
    use HealthFixtures;

    private const string ALL_TRANSPORTS = 'background,chat,channels,scheduler_memory,scheduler_tasks';

    protected function setUp(): void
    {
        self::bootKernel();
        $this->applyEveryMigration();
        $this->createQueueTable();
        $this->forgetHealth();
    }

    private function checker(): HealthChecker
    {
        return self::getContainer()->get(HealthChecker::class);
    }

    private function heartbeats(): HeartbeatRepository
    {
        return self::getContainer()->get(HeartbeatRepository::class);
    }

    /** @return array<string, bool> */
    private function verdicts(HealthReport $report): array
    {
        $verdicts = [];
        foreach ($report->checks as $check) {
            $verdicts[$check->name] = $check->ok;
        }

        return $verdicts;
    }

    private function seedEverythingAlive(): void
    {
        $now = new \DateTimeImmutable();
        $this->heartbeats()->beat(\sprintf('worker:h:%s', self::ALL_TRANSPORTS), $now);
        $this->heartbeats()->beat('gateway:h:fake', $now);
        $this->heartbeats()->markJob('job:RunDueScheduledTasks', $now, false);
    }

    public function testAnInstanceWithEverythingRunningIsHealthy(): void
    {
        $this->seedEverythingAlive();

        $report = $this->checker()->full();

        self::assertTrue($report->ok(), json_encode($report->toArray(), \JSON_THROW_ON_ERROR));
        self::assertTrue($this->checker()->ready()->ok());
    }

    public function testAMissingWorkerIsNamedByItsTransport(): void
    {
        $this->heartbeats()->beat('worker:h:background,chat', new \DateTimeImmutable());
        $this->heartbeats()->markJob('job:RunDueScheduledTasks', new \DateTimeImmutable(), false);

        $verdicts = $this->verdicts($this->checker()->full());

        self::assertTrue($verdicts['worker.chat']);
        self::assertFalse($verdicts['worker.scheduler_tasks']);
        self::assertFalse($verdicts['worker.channels']);
        self::assertFalse($verdicts['gateway.fake']);
    }

    public function testAWorkerBusyInOneHandlerIsAliveUntilTheRedeliveryTimeout(): void
    {
        $this->seedEverythingAlive();
        $tenMinutesAgo = new \DateTimeImmutable('-10 minutes');
        $name = \sprintf('worker:h:%s', self::ALL_TRANSPORTS);
        $this->heartbeats()->markBusy($name, $tenMinutesAgo);
        $this->forgetHealth();

        self::assertTrue($this->verdicts($this->checker()->full())['worker.chat'], 'a memory maintenance lasts minutes');

        $this->heartbeats()->markBusy($name, new \DateTimeImmutable('-30 minutes'));
        $this->forgetHealth();

        self::assertFalse($this->verdicts($this->checker()->full())['worker.chat']);
    }

    public function testAChatQueueThatIsNotDrainedIsReported(): void
    {
        $this->seedEverythingAlive();
        $connection = self::getContainer()->get(Connection::class);
        $old = (new \DateTimeImmutable('-10 minutes', new \DateTimeZone('UTC')))->format('Y-m-d H:i:s');
        $connection->executeStatement("INSERT INTO messenger_messages (body, headers, queue_name, created_at, available_at) VALUES ('x', '{}', 'chat', ?, ?)", [$old, $old]);

        self::assertFalse($this->verdicts($this->checker()->full())['queue.chat']);

        // a message waiting for a retry delay is not late
        $connection->executeStatement('DELETE FROM messenger_messages');
        $later = (new \DateTimeImmutable('+1 hour', new \DateTimeZone('UTC')))->format('Y-m-d H:i:s');
        $connection->executeStatement("INSERT INTO messenger_messages (body, headers, queue_name, created_at, available_at) VALUES ('x', '{}', 'chat', ?, ?)", [$old, $later]);
        $this->forgetHealth();

        self::assertTrue($this->verdicts($this->checker()->full())['queue.chat']);
    }

    public function testTheSchedulerMustHaveRunRecently(): void
    {
        $this->seedEverythingAlive();
        $this->heartbeats()->markJob('job:RunDueScheduledTasks', new \DateTimeImmutable('-6 minutes'), false);

        self::assertFalse($this->verdicts($this->checker()->full())['job.RunDueScheduledTasks']);
    }

    public function testWithoutAChannelSectionNoChannelWorkerIsExpected(): void
    {
        $settings = new class(new StaticConfigStore()) extends ChannelSettingsProvider {
            public function all(): array
            {
                return [];
            }
        };
        $checker = new HealthChecker(
            self::getContainer()->get(Connection::class),
            self::getContainer()->get('doctrine.migrations.dependency_factory'),
            $this->heartbeats(),
            new ChannelRegistry([], [], [], $settings),
            $settings,
            new ArrayAdapter(),
            new Clock(),
        );
        $this->heartbeats()->beat('worker:h:background,chat,scheduler_memory,scheduler_tasks', new \DateTimeImmutable());
        $this->heartbeats()->markJob('job:RunDueScheduledTasks', new \DateTimeImmutable(), false);

        self::assertNotContains('channels', $checker->expectedTransports());
        self::assertTrue($checker->full()->ok());
    }

    public function testAMigrationThatWasNotAppliedMakesTheInstanceNotReady(): void
    {
        self::getContainer()->get(Connection::class)->executeStatement('DELETE FROM doctrine_migration_versions');
        $this->forgetHealth();

        $verdicts = $this->verdicts($this->checker()->ready());

        self::assertTrue($verdicts['database']);
        self::assertFalse($verdicts['migrations']);
    }

    public function testADatabaseThatCannotAnswerIsReportedByTheClassOfTheErrorOnly(): void
    {
        $connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'path' => '/nonexistent-directory/ada.sqlite']);
        $checker = new HealthChecker(
            $connection,
            self::getContainer()->get('doctrine.migrations.dependency_factory'),
            $this->heartbeats(),
            self::getContainer()->get(ChannelRegistry::class),
            self::getContainer()->get(ChannelSettingsProvider::class),
            new ArrayAdapter(),
            new Clock(),
        );

        $report = $checker->full();

        self::assertFalse($report->ok());
        self::assertSame(['database'], array_map(static fn ($c): string => $c->name, $report->checks), 'nothing else is asked of a database that is down');
        self::assertStringNotContainsString('nonexistent-directory', json_encode($report->toArray(), \JSON_THROW_ON_ERROR));
    }

    public function testTheAnswerIsKeptForAFewSeconds(): void
    {
        $this->seedEverythingAlive();
        self::assertTrue($this->checker()->full()->ok());

        $this->heartbeats()->delete(\sprintf('worker:h:%s', self::ALL_TRANSPORTS));

        self::assertTrue($this->checker()->full()->ok(), 'still the answer of the last few seconds');

        $this->forgetHealth();
        self::assertFalse($this->checker()->full()->ok());
    }
}

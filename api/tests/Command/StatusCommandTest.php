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

namespace App\Tests\Command;

use App\Health\HeartbeatRepository;
use App\Message\PurgeOldNotifications;
use App\Message\UserMessage;
use App\Tests\Health\HealthFixtures;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Messenger\Envelope;
use Zenstruck\Foundry\Attribute\ResetDatabase;

#[ResetDatabase]
final class StatusCommandTest extends KernelTestCase
{
    use HealthFixtures;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->applyEveryMigration();
        $this->createQueueTable();
        $this->forgetHealth();
    }

    /** @param array<string, mixed> $input */
    private function runStatus(array $input = []): CommandTester
    {
        $tester = new CommandTester((new Application(self::$kernel))->find('ada:status'));
        $tester->execute($input);

        return $tester;
    }

    private function everythingRuns(): void
    {
        $heartbeats = self::getContainer()->get(HeartbeatRepository::class);
        $now = new \DateTimeImmutable();
        $heartbeats->beat('worker:h:background,chat,channels,scheduler_memory,scheduler_tasks', $now);
        $heartbeats->beat('gateway:h:fake', $now);
        $heartbeats->markJob('job:RunDueScheduledTasks', $now, false);
        $this->forgetHealth();
    }

    public function testItExitsWithOneWhileNothingRuns(): void
    {
        $tester = $this->runStatus();

        self::assertSame(1, $tester->getStatusCode());
        self::assertStringContainsString('NOT healthy', $tester->getDisplay());
        self::assertStringContainsString('no worker consumes chat', $tester->getDisplay());
    }

    public function testItIsHealthyWhenEverythingRuns(): void
    {
        $this->everythingRuns();

        $tester = $this->runStatus();

        self::assertSame(0, $tester->getStatusCode(), $tester->getDisplay());
        self::assertStringContainsString('RunDueScheduledTasks', $tester->getDisplay());
    }

    private function sendToFailed(object $message): void
    {
        self::getContainer()->get('messenger.transport.failed')->send(new Envelope($message));
    }

    public function testItCountsTheQueuesAndTheFailedMessagesByClassWithoutShowingThem(): void
    {
        $this->everythingRuns();
        $this->sendToFailed(new UserMessage('a private question, SECRET', 1));
        $this->sendToFailed(new UserMessage('another one, SECRET', 1));
        $this->sendToFailed(new PurgeOldNotifications());
        self::getContainer()->get(Connection::class)->executeStatement("INSERT INTO messenger_messages (body, headers, queue_name, created_at, available_at) VALUES ('x', '{}', 'chat', '2026-12-21 10:00:00', '2026-12-21 10:00:00')");

        $tester = $this->runStatus(['--json' => true]);
        $state = json_decode($tester->getDisplay(), true, flags: \JSON_THROW_ON_ERROR);

        self::assertSame(['PurgeOldNotifications' => 1, 'UserMessage' => 2], $state['failed']);
        self::assertSame(['chat' => 1, 'failed' => 3], $state['queues']);
        self::assertStringNotContainsString('SECRET', $tester->getDisplay());
        self::assertSame(['kind', 'host', 'detail', 'alive', 'beat_seconds_ago', 'busy_for_seconds'], array_keys($state['processes'][0]));
    }

    public function testTheTextOutputNeverCarriesAMessage(): void
    {
        $this->everythingRuns();
        $this->sendToFailed(new UserMessage('a private question, SECRET', 1));

        $display = $this->runStatus()->getDisplay();

        self::assertStringContainsString('UserMessage: 1', $display);
        self::assertStringNotContainsString('SECRET', $display);
    }
}

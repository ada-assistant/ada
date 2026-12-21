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
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Tester\CommandTester;
use Zenstruck\Foundry\Attribute\ResetDatabase;

#[ResetDatabase]
final class HealthWorkerCommandTest extends KernelTestCase
{
    private function check(): CommandTester
    {
        self::bootKernel();
        $tester = new CommandTester((new Application(self::$kernel))->find('ada:health:worker'));
        $tester->execute([]);

        return $tester;
    }

    private function beat(string $name, string $ago = '-5 seconds'): void
    {
        self::bootKernel();
        self::getContainer()->get(HeartbeatRepository::class)->beat($name, new \DateTimeImmutable($ago));
    }

    public function testItFailsWhileNoWorkerOfThisHostHasBeaten(): void
    {
        $this->beat('worker:another-host:chat');

        self::assertSame(1, $this->check()->getStatusCode());
    }

    public function testItSucceedsWhenEveryRowOfThisHostIsAlive(): void
    {
        $host = (string) gethostname();
        $this->beat(\sprintf('worker:%s:channels', $host));
        $this->beat(\sprintf('gateway:%s:fake', $host));
        $this->beat('worker:another-host:chat', '-1 hour');

        self::assertSame(0, $this->check()->getStatusCode(), 'the rows of other hosts are not its business');
    }

    public function testOneDeadListenerIsEnoughToFail(): void
    {
        $host = (string) gethostname();
        $this->beat(\sprintf('worker:%s:channels', $host));
        $this->beat(\sprintf('gateway:%s:fake', $host), '-10 minutes');

        $tester = $this->check();

        self::assertSame(1, $tester->getStatusCode());
        self::assertStringContainsString('gateway:', $tester->getDisplay());
    }

    public function testARecurringJobRowIsNoWorker(): void
    {
        $this->beat('job:RunDueScheduledTasks', '-1 hour');
        $this->beat(\sprintf('worker:%s:chat', gethostname()));

        self::assertSame(0, $this->check()->getStatusCode());
    }
}

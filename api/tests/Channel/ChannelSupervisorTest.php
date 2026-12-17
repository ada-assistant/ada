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

namespace App\Tests\Channel;

use App\Channel\ChannelSupervisor;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Process\Process;

final class ChannelSupervisorTest extends TestCase
{
    /** @var list<Process> */
    private array $spawned = [];

    public function testAProcessThatKeepsDyingIsStartedAgainAfterAPauseThatDoubles(): void
    {
        $clock = new MockClock();
        $supervisor = $this->supervisor($clock);
        $supervisor->watch('mattermost', [\PHP_BINARY, '-r', 'exit(3);']);

        $supervisor->tick();
        self::assertCount(1, $this->spawned);

        // it died at once: 1 s, then 2 s, then 4 s
        foreach ([1, 2, 4] as $n => $pause) {
            $this->spawned[$n]->wait();
            $supervisor->tick();
            self::assertCount($n + 1, $this->spawned, 'not started again before its pause');

            $clock->sleep($pause - 1);
            $supervisor->tick();
            self::assertCount($n + 1, $this->spawned);

            $clock->sleep(1);
            $supervisor->tick();
            self::assertCount($n + 2, $this->spawned);
        }
    }

    public function testThePauseNeverExceedsThirtySeconds(): void
    {
        $clock = new MockClock();
        $supervisor = $this->supervisor($clock);
        $supervisor->watch('mattermost', [\PHP_BINARY, '-r', 'exit(3);']);
        $supervisor->tick();

        for ($i = 0; $i < 8; ++$i) {
            $this->spawned[$i]->wait();
            $supervisor->tick();
            $clock->sleep(30);
            $supervisor->tick();
            self::assertCount($i + 2, $this->spawned);
        }
    }

    public function testAProcessThatLivedLongEnoughIsStartedAgainAtOnce(): void
    {
        $clock = new MockClock();
        $supervisor = $this->supervisor($clock);
        $supervisor->watch('queue', [\PHP_BINARY, '-r', 'exit(0);']);
        $supervisor->tick();
        $this->spawned[0]->wait();

        // the time limit of a consumer, not a crash
        $clock->sleep(3600);
        $supervisor->tick();

        self::assertCount(2, $this->spawned);
    }

    public function testOneDyingProcessLeavesTheOthersAlone(): void
    {
        $clock = new MockClock();
        $supervisor = $this->supervisor($clock);
        $supervisor->watch('dying', [\PHP_BINARY, '-r', 'exit(1);']);
        $supervisor->watch('steady', [\PHP_BINARY, '-r', 'sleep(30);']);

        $supervisor->tick();
        $this->spawned[0]->wait();
        $supervisor->tick();

        self::assertFalse($supervisor->isRunning('dying'));
        self::assertTrue($supervisor->isRunning('steady'));
        self::assertCount(2, $this->spawned);

        $supervisor->stop();
        self::assertFalse($supervisor->isRunning('steady'));
    }

    public function testWhatAProcessPrintsIsHandedOverWithItsName(): void
    {
        $supervisor = $this->supervisor(new MockClock());
        $supervisor->watch('telegram', [\PHP_BINARY, '-r', 'echo "connected";']);
        $supervisor->tick();
        $this->spawned[0]->wait();
        $seen = [];

        $supervisor->tick(static function (string $name, string $output) use (&$seen): void {
            $seen[] = [$name, $output];
        });

        self::assertSame([['telegram', 'connected']], $seen);
    }

    protected function tearDown(): void
    {
        foreach ($this->spawned as $process) {
            $process->stop(0);
        }
    }

    private function supervisor(MockClock $clock): ChannelSupervisor
    {
        return new ChannelSupervisor(function (array $command): Process {
            return $this->spawned[] = new Process($command);
        }, $clock, new NullLogger());
    }
}

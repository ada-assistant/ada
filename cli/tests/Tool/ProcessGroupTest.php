<?php

declare(strict_types=1);

namespace Ada\Cli\Tests\Tool;

use Ada\Cli\Tool\Shell\ProcessGroup;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

final class ProcessGroupTest extends TestCase
{
    public function testSetsidIsPreferredThenPerlThenNothing(): void
    {
        $both = static fn (string $name): string => '/bin/'.$name;
        $perlOnly = static fn (string $name): ?string => 'perl' === $name ? '/usr/bin/perl' : null;
        $none = static fn (string $name): ?string => null;

        self::assertSame(['/bin/setsid', '/bin/sh', '-c', 'x'], ProcessGroup::detect($both)->wrap(['/bin/sh', '-c', 'x']));
        $perl = ProcessGroup::detect($perlOnly)->wrap(['/bin/sh', '-c', 'x']);
        self::assertSame('/usr/bin/perl', $perl[0]);
        self::assertSame(['/bin/sh', '-c', 'x'], \array_slice($perl, -3));
        self::assertFalse(ProcessGroup::detect($none)->isAvailable());
        self::assertSame(['/bin/sh'], ProcessGroup::detect($none)->wrap(['/bin/sh']));
    }

    public function testTerminateTakesTheChildrenOfTheLeaderAlong(): void
    {
        $group = ProcessGroup::detect();
        if (!$group->isAvailable()) {
            self::markTestSkipped('No process group launcher (setsid or perl) here.');
        }

        $process = new Process($group->wrap(['/bin/sh', '-c', 'sleep 300 & echo $!; wait']));
        $process->start();
        $pgid = $process->getPid();
        $deadline = microtime(true) + 5;
        while ('' === trim($process->getOutput()) && microtime(true) < $deadline) {
            usleep(20_000);
        }
        $child = (int) trim($process->getOutput());
        self::assertGreaterThan(1, $child);
        self::assertTrue(self::isAlive($child));

        $group->terminate($process, $pgid, 2.0);

        self::assertFalse($process->isRunning());
        self::assertFalse(self::isAlive($child));
    }

    public function testASignalNeverTargetsInitOrAnInvalidGroup(): void
    {
        $group = new ProcessGroup(['setsid']);

        $group->signal(1, 'KILL');
        $group->signal(0, 'KILL');
        $group->signal(12345, 'KILL; echo x');

        self::assertTrue($group->isAvailable());
    }

    public static function isAlive(int $pid): bool
    {
        // a killed child is reaped by init a moment later: give it a chance to disappear
        for ($i = 0; $i < 20; ++$i) {
            $check = new Process(['/bin/sh', '-c', 'kill -0 "$0" 2>/dev/null', (string) $pid]);
            $check->run();
            if (!$check->isSuccessful() || self::isZombie($pid)) {
                return false;
            }
            usleep(50_000);
        }

        return true;
    }

    // an init that does not reap leaves the killed child as a zombie, which still answers `kill -0`
    private static function isZombie(int $pid): bool
    {
        $stat = @file_get_contents('/proc/'.$pid.'/stat');

        return false !== $stat && 1 === preg_match('/\) Z /', $stat);
    }
}

<?php

declare(strict_types=1);

namespace Ada\Cli\Tests\Tool;

use Ada\Cli\Policy\DenyList;
use Ada\Cli\Policy\PathGuard;
use Ada\Cli\Policy\Workspace;
use Ada\Cli\Sandbox\NoSandbox;
use Ada\Cli\Tool\Shell\Interruption;
use Ada\Cli\Tool\ShellRun;
use Ada\Cli\Tui\Input\CancelKeyWatcher;
use PHPUnit\Framework\TestCase;

final class ShellRunInterruptionTest extends TestCase
{
    use WorkspaceFixtureTrait;

    public function testARunningCommandStopsWhenAskedAndKeepsWhatItPrinted(): void
    {
        $this->createWorkspace();
        $interruption = new Interruption();
        $polls = 0;
        // the watcher is where the heartbeat goes on; here it asks for the stop once the command has printed
        $interruption->whileWaiting(function () use ($interruption, &$polls): void {
            if (++$polls > 1 && is_file($this->root.'/started')) {
                $interruption->request();
            }
        });
        $tool = new ShellRun(new PathGuard(Workspace::open($this->root), new DenyList()), new NoSandbox(), interruption: $interruption);

        $start = microtime(true);
        $result = json_decode($tool->call(['command' => 'echo before; touch started; sleep 30; echo after', 'timeout' => 60]), true, flags: \JSON_THROW_ON_ERROR);

        self::assertLessThan(10.0, microtime(true) - $start);
        self::assertSame('stopped by the user before it finished', $result['interrupted']);
        self::assertSame("before\n", $result['stdout']);
        self::assertFalse($result['timed_out']);
    }

    public function testAStopAskedForBeforeTheCommandStartedIsNotItsOwn(): void
    {
        $this->createWorkspace();
        $interruption = new Interruption();
        $interruption->request();
        $tool = new ShellRun(new PathGuard(Workspace::open($this->root), new DenyList()), new NoSandbox(), interruption: $interruption);

        $result = json_decode($tool->call(['command' => 'echo done']), true, flags: \JSON_THROW_ON_ERROR);

        self::assertSame("done\n", $result['stdout']);
        self::assertArrayNotHasKey('interrupted', $result);
    }

    public function testEscapeAndCtrlCStopWhileOtherKeysAreKeptForLater(): void
    {
        foreach (["\x1b" => true, "\x03" => true, "\x1b[27u" => true, "\x1b[99;5u" => true, "\x1b[A" => false, 'next message' => false] as $keys => $stops) {
            $interruption = new Interruption();
            $pending = [(string) $keys];
            $watcher = new CancelKeyWatcher($interruption, static function () use (&$pending): string {
                return array_shift($pending) ?? '';
            });
            $interruption->whileWaiting($watcher(...));

            self::assertSame($stops, $interruption->poll(), json_encode((string) $keys, \JSON_THROW_ON_ERROR));
            self::assertSame($stops ? '' : (string) $keys, $watcher->takeTypedAhead());
        }
    }
}

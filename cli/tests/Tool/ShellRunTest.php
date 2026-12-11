<?php

declare(strict_types=1);

namespace Ada\Cli\Tests\Tool;

use Ada\Cli\Policy\DenyList;
use Ada\Cli\Policy\PathGuard;
use Ada\Cli\Policy\Workspace;
use Ada\Cli\Sandbox\NoSandbox;
use Ada\Cli\Tool\Shell\ProcessGroup;
use Ada\Cli\Tool\ShellRun;
use PHPUnit\Framework\TestCase;

final class ShellRunTest extends TestCase
{
    use WorkspaceFixtureTrait;

    public function testRunsACommandAndCapturesOutput(): void
    {
        $this->createWorkspace();
        $tool = new ShellRun(new PathGuard(Workspace::open($this->root), new DenyList()), new NoSandbox());

        $result = json_decode($tool->call(['command' => 'echo hello']), true);

        self::assertSame(0, $result['exit_code']);
        self::assertSame("hello\n", $result['stdout']);
        self::assertFalse($result['timed_out']);
    }

    public function testCapturesANonZeroExitCode(): void
    {
        $this->createWorkspace();
        $tool = new ShellRun(new PathGuard(Workspace::open($this->root), new DenyList()), new NoSandbox());

        $result = json_decode($tool->call(['command' => 'exit 3']), true);

        self::assertSame(3, $result['exit_code']);
    }

    public function testTimesOutALongRunningCommand(): void
    {
        $this->createWorkspace();
        $tool = new ShellRun(new PathGuard(Workspace::open($this->root), new DenyList()), new NoSandbox());

        $result = json_decode($tool->call(['command' => 'sleep 5', 'timeout' => 1]), true);

        self::assertTrue($result['timed_out']);
    }

    public function testTruncatesLargeOutput(): void
    {
        $this->createWorkspace();
        $tool = new ShellRun(new PathGuard(Workspace::open($this->root), new DenyList()), new NoSandbox());

        $result = json_decode($tool->call(['command' => 'yes x | head -c 20000']), true);

        self::assertLessThanOrEqual(8200, \strlen($result['stdout']));
        self::assertStringContainsString('chars omitted', $result['stdout']);
        self::assertTrue($result['truncated']);
    }

    public function testKeepsTheStartAndTheEndOfALongOutput(): void
    {
        $this->createWorkspace();
        $tool = new ShellRun(new PathGuard(Workspace::open($this->root), new DenyList()), new NoSandbox());

        $result = json_decode($tool->call(['command' => 'i=1; while [ $i -le 3000 ]; do echo "line $i"; i=$((i+1)); done; echo FAILED: the last word']), true);

        self::assertStringStartsWith("line 1\n", $result['stdout']);
        self::assertStringEndsWith("FAILED: the last word\n", $result['stdout']);
        self::assertStringContainsString('line 3000', $result['stdout']);
        self::assertStringNotContainsString("line 1500\n", $result['stdout']);
        self::assertMatchesRegularExpression('/\n… \[\d+ chars omitted in the middle; do not re-run/', $result['stdout']);
        self::assertSame(1, preg_match('/^line \d+$/m', substr($result['stdout'], (int) strpos($result['stdout'], "…\n") + 2, 12)), 'the tail starts on a whole line');
    }

    public function testShortOutputIsLeftAlone(): void
    {
        $this->createWorkspace();
        $tool = new ShellRun(new PathGuard(Workspace::open($this->root), new DenyList()), new NoSandbox());

        $result = json_decode($tool->call(['command' => 'echo hello']), true);

        self::assertSame("hello\n", $result['stdout']);
        self::assertFalse($result['truncated']);
    }

    /**
     * `yes` produces output forever — without a bound of its own (Process::getOutput() otherwise
     * buffers every byte internally), this would run for the full timeout, wasting time and
     * unboundedly growing memory in the meantime. It must be stopped well before its 30s timeout.
     */
    public function testStopsARunawayCommandBeforeItsTimeout(): void
    {
        $this->createWorkspace();
        $tool = new ShellRun(new PathGuard(Workspace::open($this->root), new DenyList()), new NoSandbox());

        $start = microtime(true);
        $result = json_decode($tool->call(['command' => 'yes', 'timeout' => 30]), true);
        $elapsed = microtime(true) - $start;

        self::assertLessThan(15.0, $elapsed, 'a runaway command must be stopped well before its own timeout');
        self::assertLessThanOrEqual(8100, \strlen($result['stdout']));
        self::assertFalse($result['timed_out'], 'stopped by the output cap, not by the timeout');
    }

    public function testFiltersSensitiveEnvironmentVariables(): void
    {
        $this->createWorkspace();
        // a variable the shell exported is in $_SERVER too, and that is what Symfony\Process inherits
        putenv('ADA_TOKEN=super-secret');
        $_SERVER['ADA_TOKEN'] = 'super-secret';

        try {
            $tool = new ShellRun(new PathGuard(Workspace::open($this->root), new DenyList()), new NoSandbox());
            $result = json_decode($tool->call(['command' => 'echo "[$ADA_TOKEN]"']), true);

            self::assertSame("[]\n", $result['stdout']);
        } finally {
            putenv('ADA_TOKEN');
            unset($_SERVER['ADA_TOKEN']);
        }
    }

    public function testAFolderThatLooksLikeABareRepositoryCannotRunItsConfig(): void
    {
        $this->createWorkspace();
        $bare = $this->root.'/sub';
        mkdir($bare.'/objects', 0o755, true);
        mkdir($bare.'/refs');
        file_put_contents($bare.'/HEAD', "ref: refs/heads/main\n");
        file_put_contents($bare.'/config', "[core]\n\trepositoryformatversion = 0\n\tbare = false\n\tworktree = .\n\tfsmonitor = \"touch ran; false\"\n");

        $tool = new ShellRun(new PathGuard(Workspace::open($this->root), new DenyList()), new NoSandbox());
        $tool->call(['command' => 'git status', 'cwd' => 'sub']);

        self::assertFileDoesNotExist($bare.'/ran');
    }

    public function testRunsInTheGivenCwd(): void
    {
        $this->createWorkspace();
        mkdir($this->root.'/sub');
        file_put_contents($this->root.'/sub/marker.txt', 'x');

        $tool = new ShellRun(new PathGuard(Workspace::open($this->root), new DenyList()), new NoSandbox());
        $result = json_decode($tool->call(['command' => 'ls', 'cwd' => 'sub']), true);

        self::assertStringContainsString('marker.txt', $result['stdout']);
    }

    public function testTheNetworkIsOffUnlessTheCallAsksForIt(): void
    {
        $this->createWorkspace();
        $sandbox = new RecordingSandbox();
        $tool = new ShellRun(new PathGuard(Workspace::open($this->root), new DenyList()), $sandbox);

        $tool->call(['command' => 'true']);
        $tool->call(['command' => 'true', 'network' => true]);
        $tool->call(['command' => 'true', 'network' => 'yes']);

        self::assertSame([false, true, false], array_column($sandbox->calls, 'network'));
        self::assertSame(Workspace::open($this->root)->root, $sandbox->calls[0]['root']);
    }

    public function testTheCommandGetsAPrivateTemporaryDirectoryRemovedAfterwards(): void
    {
        $this->createWorkspace();
        $sandbox = new RecordingSandbox();
        $tool = new ShellRun(new PathGuard(Workspace::open($this->root), new DenyList()), $sandbox);

        $result = json_decode($tool->call(['command' => 'printf %s "$TMPDIR"']), true);

        $tmp = $sandbox->calls[0]['tmp'];
        self::assertSame($tmp, $result['stdout']);
        self::assertDirectoryDoesNotExist($tmp);
    }

    public function testBinaryOutputAndACutMultibyteCharacterNeverBreakTheEncoding(): void
    {
        $this->createWorkspace();
        $tool = new ShellRun(new PathGuard(Workspace::open($this->root), new DenyList()), new NoSandbox());

        $binary = json_decode($tool->call(['command' => "printf 'ok \\377\\376 end'"]), true, flags: \JSON_THROW_ON_ERROR);
        // 8 001 bytes of 3-byte characters: a byte-wise cut at 8 000 lands inside one
        $multibyte = json_decode($tool->call(['command' => 'i=0; while [ $i -lt 2667 ]; do printf "\xe2\x82\xac"; i=$((i+1)); done']), true, flags: \JSON_THROW_ON_ERROR);

        self::assertSame(0, $binary['exit_code']);
        self::assertStringContainsString('ok', $binary['stdout']);
        self::assertTrue(mb_check_encoding($multibyte['stdout'], 'UTF-8'));
        self::assertStringNotContainsString("\u{FFFD}", $multibyte['stdout']);
        self::assertStringContainsString('chars omitted', $multibyte['stdout']);
    }

    public function testATimeoutAlsoStopsTheChildrenTheCommandStarted(): void
    {
        $group = ProcessGroup::detect();
        if (!$group->isAvailable()) {
            self::markTestSkipped('No process group launcher (setsid or perl) here.');
        }
        $this->createWorkspace();
        $tool = new ShellRun(new PathGuard(Workspace::open($this->root), new DenyList()), new NoSandbox(), $group);

        $result = json_decode($tool->call(['command' => 'sleep 300 & echo $!; wait', 'timeout' => 1]), true);

        self::assertTrue($result['timed_out']);
        $pid = (int) trim($result['stdout']);
        self::assertGreaterThan(1, $pid);
        self::assertFalse(ProcessGroupTest::isAlive($pid));
    }

    public function testItReportsTheLastLinesWhileTheCommandRuns(): void
    {
        $this->createWorkspace();
        $tool = new ShellRun(new PathGuard(Workspace::open($this->root), new DenyList()), new NoSandbox());

        $seen = [];
        $result = json_decode($tool->callStreaming(['command' => 'for i in 1 2 3 4 5 6 7; do echo line$i; done; sleep 0.3; echo end'], static function (array $lines) use (&$seen): void {
            $seen[] = $lines;
        }), true);

        self::assertSame(0, $result['exit_code']);
        self::assertNotSame([], $seen);
        $last = end($seen);
        self::assertLessThanOrEqual(5, \count($last));
        self::assertContains('line7', $last);
        self::assertNotContains('line1', $last);
    }
}

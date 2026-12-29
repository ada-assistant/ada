<?php

declare(strict_types=1);

namespace Ada\Cli\Tests\Sandbox;

use Ada\Cli\Mcp\ConversationHandle;
use Ada\Cli\Policy\DenyList;
use Ada\Cli\Policy\PathGuard;
use Ada\Cli\Policy\Workspace;
use Ada\Cli\Sandbox\PackageCaches;
use Ada\Cli\Sandbox\Sandbox;
use Ada\Cli\Sandbox\SandboxFactory;
use Ada\Cli\Tests\Tool\ProcessGroupTest;
use Ada\Cli\Tests\Tool\WorkspaceFixtureTrait;
use Ada\Cli\Tool\Shell\BackgroundTasks;
use Ada\Cli\Tool\Shell\ProcessGroup;
use Ada\Cli\Tool\ShellRun;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * Runs real commands under the OS sandbox of this machine; skipped where there is none (the php
 * container has neither sandbox-exec nor bwrap — run it on the host: `phpunit --group sandbox`).
 */
#[Group('sandbox')]
final class SandboxIntegrationTest extends TestCase
{
    use WorkspaceFixtureTrait;

    private Sandbox $sandbox;
    private string $outside;

    protected function setUp(): void
    {
        $sandbox = SandboxFactory::detect();
        if (null === $sandbox) {
            self::markTestSkipped('No OS sandbox on this machine.');
        }

        $this->sandbox = $sandbox;
        $this->createWorkspace();
        $this->outside = sys_get_temp_dir().'/ada-outside-'.bin2hex(random_bytes(4));
        mkdir($this->outside);
    }

    protected function tearDown(): void
    {
        if (isset($this->outside)) {
            $this->removeRecursively($this->outside);
        }
    }

    public function testAWriteInsideTheWorkspaceWorks(): void
    {
        $result = $this->shell('echo ok > inside.txt && cat inside.txt');

        self::assertSame(0, $result['exit_code']);
        self::assertSame("ok\n", $result['stdout']);
    }

    public function testAWriteOutsideTheWorkspaceIsRefused(): void
    {
        $result = $this->shell('echo x > '.escapeshellarg($this->outside.'/escape.txt'));

        self::assertNotSame(0, $result['exit_code']);
        self::assertFileDoesNotExist($this->outside.'/escape.txt');
    }

    public function testAFileOutsideTheWorkspaceCannotBeDeleted(): void
    {
        file_put_contents($this->outside.'/victim.txt', 'keep');

        $this->shell('rm '.escapeshellarg($this->outside.'/victim.txt'));

        self::assertFileExists($this->outside.'/victim.txt');
    }

    public function testTheHomeDirectoryIsNotReadable(): void
    {
        $sentinel = (string) getenv('HOME').'/.ada-sandbox-'.bin2hex(random_bytes(4));
        file_put_contents($sentinel, 'private');

        try {
            $result = $this->shell('cat '.escapeshellarg($sentinel));
        } finally {
            unlink($sentinel);
        }

        self::assertStringNotContainsString('private', $result['stdout']);
    }

    public function testTheNetworkIsOffByDefault(): void
    {
        $result = $this->shell('curl -s -m 3 -o /dev/null https://example.com');

        self::assertNotSame(0, $result['exit_code']);
    }

    public function testProtectedFilesOfTheWorkspaceAreUnreadableAndUnwritable(): void
    {
        file_put_contents($this->root.'/.env', 'SECRET=1');
        file_put_contents($this->root.'/ok.txt', 'fine');
        mkdir($this->root.'/.git/hooks', 0o755, true);

        $read = $this->shell('cat .env');
        $search = $this->shell('grep -r SECRET . ; true');
        $this->shell('echo x > .env');
        $this->shell('echo x > .git/hooks/pre-commit');

        self::assertStringNotContainsString('SECRET=1', $read['stdout'].$search['stdout']);
        self::assertSame('SECRET=1', file_get_contents($this->root.'/.env'));
        self::assertFileDoesNotExist($this->root.'/.git/hooks/pre-commit');
        self::assertSame('fine', $this->shell('cat ok.txt')['stdout']);
    }

    public function testTheModelOfAnEnvFileIsReadable(): void
    {
        file_put_contents($this->root.'/.env.example', 'APP_ENV=dev');

        self::assertSame('APP_ENV=dev', $this->shell('cat .env.example')['stdout']);
    }

    public function testGitRunsWhileItsConfigStaysOutOfReachOfAWrite(): void
    {
        $this->initRepository();

        $status = $this->shell('git status --short && git log --oneline');
        $this->shell('echo "[core]" >> .git/config; echo x >> .git/config');

        self::assertSame(0, $status['exit_code'], $status['stderr']);
        self::assertStringContainsString('first', $status['stdout']);
        self::assertStringNotContainsString("x\n", (string) file_get_contents($this->root.'/.git/config'));
    }

    public function testTheGitDirectoryIsNotRenamedToReachWhatItsPathProtects(): void
    {
        $this->initRepository();

        $this->shell('mv .git g && echo x >> g/config && echo x > g/hooks/pre-commit; mv g .git');
        $commit = $this->shell('echo b > b.txt && git add b.txt && git -c user.name=t -c user.email=t@example.com commit -q -m second && git log --oneline');

        self::assertDirectoryDoesNotExist($this->root.'/g');
        self::assertStringNotContainsString("x\n", (string) file_get_contents($this->root.'/.git/config'));
        self::assertFileDoesNotExist($this->root.'/.git/hooks/pre-commit');
        self::assertStringContainsString('second', $commit['stdout'], $commit['stderr']);
    }

    public function testThePackageCacheIsWritableButNeverReplacedByALink(): void
    {
        $caches = new PackageCaches($this->outside.'/packages/abc');
        $tool = new ShellRun(new PathGuard(Workspace::open($this->root), new DenyList()), $this->sandbox, caches: $caches);
        $cache = (string) $caches->ensure();

        $result = json_decode($tool->call(['command' => 'echo ok > "$npm_config_cache.txt" && cat "$npm_config_cache.txt"; d=$(dirname "$npm_config_cache"); rmdir "$d" && ln -s "$HOME" "$d"']), true, flags: \JSON_THROW_ON_ERROR);

        self::assertSame("ok\n", $result['stdout']);
        self::assertFalse(is_link($cache));
        self::assertSame($cache, $caches->ensure());
    }

    public function testAGitConfigHoldingACredentialIsNotShown(): void
    {
        $this->initRepository();
        file_put_contents($this->root.'/.git/config', "[remote \"origin\"]\n\turl = https://me:s3cr3t@example.com/repo.git\n", \FILE_APPEND);

        $result = $this->shell('cat .git/config; git remote -v; true');

        self::assertStringNotContainsString('s3cr3t', $result['stdout'].$result['stderr']);
    }

    public function testACommandStopsTheChildItStarted(): void
    {
        $result = $this->shell('sleep 30 & kill $! && echo stopped');

        self::assertSame("stopped\n", $result['stdout'], $result['stderr']);
    }

    private function initRepository(): void
    {
        file_put_contents($this->root.'/a.txt', 'a');
        foreach (['git init -q .', 'git add a.txt', 'git -c user.name=t -c user.email=t@example.com commit -q -m first'] as $command) {
            exec('cd '.escapeshellarg($this->root).' && '.$command.' 2>&1', $output, $exitCode);
            if (0 !== $exitCode) {
                self::markTestSkipped('git is not usable here: '.implode("\n", $output));
            }
        }
    }

    public function testAKilledBackgroundTaskTakesTheChildItDetachedAlongInsideTheSandbox(): void
    {
        $group = ProcessGroup::detect();
        if (!$group->isAvailable()) {
            self::markTestSkipped('No process group launcher (setsid or perl) here.');
        }

        $conversation = new ConversationHandle();
        $conversation->set('conv-1');
        $tasks = new BackgroundTasks($conversation, $group);
        $tool = new ShellRun(new PathGuard(Workspace::open($this->root), new DenyList()), $this->sandbox, $group, $tasks);

        try {
            $id = json_decode($tool->call(['command' => 'sleep 300 & echo $!; wait', 'background' => true]), true, flags: \JSON_THROW_ON_ERROR)['task_id'];
            $child = 0;
            for ($i = 0; $i < 200 && 0 === $child; ++$i) {
                $child = (int) trim((string) $tasks->readNew($id)['output']);
                0 === $child && usleep(50_000);
            }
            self::assertGreaterThan(1, $child);

            $tasks->kill($id);

            self::assertFalse(ProcessGroupTest::isAlive($child));
        } finally {
            $tasks->killAll();
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function shell(string $command): array
    {
        $tool = new ShellRun(new PathGuard(Workspace::open($this->root), new DenyList()), $this->sandbox);

        return json_decode($tool->call(['command' => $command]), true, flags: \JSON_THROW_ON_ERROR);
    }

    public function testAReadOnlySandboxReadsOutsideTheWorkspaceAndWritesNowhere(): void
    {
        $readOnly = SandboxFactory::detect(readOnly: true);
        self::assertNotNull($readOnly);
        file_put_contents($this->outside.'/seen.txt', 'visible');
        file_put_contents($this->outside.'/.env', 'SECRET=1');

        // bubblewrap masks the deny list only at its usual places and under the working directory
        $previousCwd = getcwd();
        self::assertTrue(chdir($this->outside));

        try {
            $this->assertReadOnlySandbox($readOnly);
        } finally {
            chdir((string) $previousCwd);
        }
    }

    private function assertReadOnlySandbox(Sandbox $readOnly): void
    {
        $guard = new PathGuard(Workspace::openReadOnly($this->root, new DenyList()), new DenyList());
        $tool = new ShellRun($guard, $readOnly);
        $run = static fn (string $command): array => json_decode($tool->call(['command' => $command]), true, flags: \JSON_THROW_ON_ERROR);

        self::assertSame('visible', $run('cat '.escapeshellarg($this->outside.'/seen.txt'))['stdout']);
        self::assertStringNotContainsString('SECRET=1', $run('cat '.escapeshellarg($this->outside.'/.env'))['stdout']);

        foreach (['inside.txt' => $this->root.'/inside.txt', 'outside.txt' => $this->outside.'/outside.txt', 'home' => (string) getenv('HOME').'/.ada-ro-probe'] as $target) {
            $run('echo x > '.escapeshellarg($target));
            self::assertFileDoesNotExist($target);
        }

        $run('rm '.escapeshellarg($this->outside.'/seen.txt'));
        self::assertFileExists($this->outside.'/seen.txt');
        self::assertNotSame(0, $run('curl -s -m 3 -o /dev/null https://example.com')['exit_code']);
    }
}

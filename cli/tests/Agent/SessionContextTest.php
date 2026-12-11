<?php

declare(strict_types=1);

namespace Ada\Cli\Tests\Agent;

use Ada\Cli\Agent\SessionContext;
use Ada\Cli\Policy\DenyList;
use Ada\Cli\Policy\PathGuard;
use Ada\Cli\Policy\Workspace;
use Ada\Cli\Tests\Support\FrozenClock;
use Ada\Cli\Tests\Tool\WorkspaceFixtureTrait;
use PHPUnit\Framework\TestCase;

final class SessionContextTest extends TestCase
{
    use WorkspaceFixtureTrait;

    public function testDescribesTheMachineAndTheGitState(): void
    {
        $session = $this->gather(self::git(
            "## main...origin/main [ahead 1]\n M cli/src/A.php\nA  b.php\n?? notes.md\n",
            "1b79750f fix: hide declined invitations\n34a3075e feat: align ctrl+c\n",
        ));

        self::assertStringStartsWith('## Session', $session);
        self::assertStringContainsString('- Date: 1970-01-12 (', $session);
        self::assertStringContainsString('- Platform: ', $session);
        self::assertStringContainsString('- Root: '.$this->root, $session);
        self::assertStringContainsString('- Git: branch main (tracking origin/main [ahead 1]), 2 modified, 1 untracked', $session);
        self::assertStringContainsString("  - M cli/src/A.php\n  - A b.php\n  - ?? notes.md", $session);
        self::assertStringContainsString("- Recent commits:\n  - 1b79750f fix: hide declined invitations\n  - 34a3075e feat: align ctrl+c", $session);
    }

    public function testACleanBranchIsSaidToBeClean(): void
    {
        $session = $this->gather(self::git("## main\n", "abc123 first\n"));

        self::assertStringContainsString('- Git: branch main, clean', $session);
    }

    public function testARepositoryWithoutCommitsHasNoLog(): void
    {
        $session = $this->gather(self::git("## No commits yet on main\n?? a.txt\n", null));

        self::assertStringContainsString('branch main (no commits yet), 0 modified, 1 untracked', $session);
        self::assertStringNotContainsString('Recent commits', $session);
    }

    public function testThereIsNoGitLineWhenGitFails(): void
    {
        $session = $this->gather(static fn (array $argv): ?string => null);

        self::assertStringContainsString('- Root: '.$this->root, $session);
        self::assertStringNotContainsString('Git', $session);
    }

    public function testAnUnavailableBinaryDoesNotBreakTheSnapshot(): void
    {
        $this->createWorkspace();
        $guard = new PathGuard(Workspace::open($this->root), new DenyList());

        $session = SessionContext::gather($guard, new FrozenClock());

        self::assertStringStartsWith('## Session', $session);
    }

    public function testTheChangedFilesAreCapped(): void
    {
        $status = "## main\n";
        for ($i = 1; $i <= 25; ++$i) {
            $status .= " M file{$i}.php\n";
        }

        $session = $this->gather(self::git($status, null));

        self::assertStringContainsString('file20.php', $session);
        self::assertStringNotContainsString('file21.php', $session);
        self::assertStringContainsString('  - … and 5 more', $session);
        self::assertStringContainsString('25 modified', $session);
    }

    public function testADeniedPathIsNotNamed(): void
    {
        $session = $this->gather(self::git("## main\n M .env\n M src/ok.php\nR  old.txt -> .env.local\n", null));

        self::assertStringNotContainsString('.env', $session);
        self::assertStringContainsString("  - M (denied path)\n  - M src/ok.php\n  - R (denied path)", $session);
    }

    public function testControlCharactersAndLongLinesAreNeutralised(): void
    {
        $subject = "abc123 fix\e[31m: ".str_repeat('x', 300);

        $session = $this->gather(self::git("## main\n", $subject."\n"));

        self::assertStringNotContainsString("\e", $session);
        self::assertStringNotContainsString(str_repeat('x', 200), $session);
    }

    public function testTheSectionStaysWithinItsBudget(): void
    {
        $status = "## main\n";
        for ($i = 0; $i < 20; ++$i) {
            $status .= ' M '.str_repeat('d/', 40).$i.".php\n";
        }

        $session = $this->gather(self::git($status, str_repeat('abc123 '.str_repeat('y', 100)."\n", 5)));

        self::assertLessThanOrEqual(SessionContext::MAX_LENGTH, mb_strlen($session));
    }

    public function testGitIsRunWithoutLettingTheRepositoryConfigExecuteAnything(): void
    {
        $calls = [];
        $this->gather(static function (array $argv) use (&$calls): ?string {
            $calls[] = $argv;

            return null;
        });

        self::assertNotEmpty($calls);
        foreach ($calls as $argv) {
            self::assertSame('git', $argv[0]);
            self::assertContains('core.fsmonitor=false', $argv);
        }
    }

    /**
     * @return \Closure(list<string>): ?string
     */
    private static function git(string $status, ?string $log): \Closure
    {
        return static fn (array $argv): ?string => \in_array('status', $argv, true) ? $status : $log;
    }

    /**
     * @param \Closure(list<string>): ?string $run
     */
    private function gather(\Closure $run): string
    {
        $this->createWorkspace();
        $guard = new PathGuard(Workspace::open($this->root), new DenyList());

        return SessionContext::gather($guard, new FrozenClock(1_000_000.0), $run);
    }
}

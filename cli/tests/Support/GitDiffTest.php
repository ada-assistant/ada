<?php

declare(strict_types=1);

namespace Ada\Cli\Tests\Support;

use Ada\Cli\Policy\DenyList;
use Ada\Cli\Policy\PathGuard;
use Ada\Cli\Policy\Workspace;
use Ada\Cli\Support\Git;
use Ada\Cli\Support\GitDiff;
use Ada\Cli\Tests\Tool\WorkspaceFixtureTrait;
use PHPUnit\Framework\TestCase;

final class GitDiffTest extends TestCase
{
    use WorkspaceFixtureTrait;

    public function testShowsTheStatThenTheDiffOfTheChangedFiles(): void
    {
        $calls = [];
        $markdown = GitDiff::render($this->guard(), $this->git($calls, "src/A.php\0src/B.php\0"), staged: false);

        self::assertStringContainsString("```\n STAT\n```", $markdown);
        self::assertStringContainsString("```diff\n-old\n+new\n```", $markdown);
        self::assertSame(['--name-only', '--stat', ''], array_map(static fn (array $c): string => $c['mode'], $calls));
        self::assertSame(['src/A.php', 'src/B.php'], $calls[2]['paths']);
    }

    public function testEveryCommandCarriesTheHardeningOptions(): void
    {
        $calls = [];
        GitDiff::render($this->guard(), $this->git($calls, "a.php\0"), staged: true);

        foreach ($calls as $call) {
            self::assertSame(Git::PREFIX, \array_slice($call['argv'], 0, \count(Git::PREFIX)));
            self::assertContains('--no-ext-diff', $call['argv']);
            self::assertContains('--no-textconv', $call['argv']);
            self::assertContains('--cached', $call['argv']);
        }
        self::assertContains('--literal-pathspecs', $calls[1]['argv']);
    }

    public function testADeniedPathNeverReachesGitNorTheOutput(): void
    {
        $calls = [];
        $markdown = GitDiff::render($this->guard(), $this->git($calls, ".env\0config/secret.pem\0src/A.php\0"), staged: false);

        self::assertSame(['src/A.php'], $calls[1]['paths']);
        self::assertNotNull($markdown);

        $none = GitDiff::render($this->guard(), $this->git($calls, ".env\0"), staged: false);
        self::assertSame('', $none, 'only a denied file changed: nothing to show');
    }

    public function testOnlyKeepsTheNamedPathsWhateverTheirSpelling(): void
    {
        $calls = [];
        GitDiff::render($this->guard(), $this->git($calls, "src/A.php\0src/B.php\0src/C.php\0"), staged: false, only: ['./src/A.php', realpath($this->root).'/src/C.php', 'untouched.php']);

        self::assertSame(['src/A.php', 'src/C.php'], $calls[1]['paths']);
    }

    public function testNothingChangedIsAnEmptyStringAndAFailureIsNull(): void
    {
        $calls = [];

        self::assertSame('', GitDiff::render($this->guard(), $this->git($calls, ''), staged: false));
        self::assertNull(GitDiff::render($this->guard(), static fn (array $argv): ?string => null, staged: false));
    }

    public function testALongDiffIsCutAndSaysSo(): void
    {
        $calls = [];
        $long = implode("\n", array_fill(0, GitDiff::MAX_LINES + 50, '+line'));

        $markdown = GitDiff::render($this->guard(), $this->git($calls, "a.php\0", $long), staged: false);

        self::assertSame(GitDiff::MAX_LINES, substr_count($markdown, '+line'));
        self::assertStringContainsString('run `git diff` for the rest', $markdown);
    }

    public function testTheFenceOutgrowsABacktickRunInTheDiff(): void
    {
        $calls = [];

        $markdown = GitDiff::render($this->guard(), $this->git($calls, "README.md\0", "+```php\n+echo 1;\n+```"), staged: false);

        self::assertStringContainsString("````diff\n+```php", $markdown);
        self::assertStringEndsWith("+```\n````", $markdown);
    }

    private function guard(): PathGuard
    {
        $this->createWorkspace();

        return new PathGuard(Workspace::open($this->root), new DenyList());
    }

    /**
     * @param list<array{argv: list<string>, mode: string, paths: list<string>}> $calls
     *
     * @return \Closure(list<string>): ?string
     */
    private function git(array &$calls, string $names, string $diff = "-old\n+new"): \Closure
    {
        return static function (array $argv) use (&$calls, $names, $diff): string {
            $separator = array_search('--', $argv, true);
            $mode = match (true) {
                \in_array('--name-only', $argv, true) => '--name-only',
                \in_array('--stat', $argv, true) => '--stat',
                default => '',
            };
            $calls[] = ['argv' => $argv, 'mode' => $mode, 'paths' => false === $separator ? [] : \array_slice($argv, $separator + 1)];

            return match ($mode) {
                '--name-only' => $names,
                '--stat' => " STAT\n",
                default => $diff,
            };
        };
    }
}

<?php

declare(strict_types=1);

namespace Ada\Cli\Tests\Tool;

use Ada\Cli\Policy\DenyList;
use Ada\Cli\Policy\PathGuard;
use Ada\Cli\Policy\Workspace;
use Ada\Cli\Tool\FsSearch;
use Ada\Cli\Tool\ToolCallException;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\ExecutableFinder;

final class FsSearchTest extends TestCase
{
    use WorkspaceFixtureTrait;

    public function testFindsALiteralMatch(): void
    {
        $this->createWorkspace();
        file_put_contents($this->root.'/a.php', "<?php\nfunction hello() {}\n");
        file_put_contents($this->root.'/b.php', "<?php\n// nothing here\n");

        $tool = new FsSearch(new PathGuard(Workspace::open($this->root), new DenyList()), $this->noRipgrep());
        $result = json_decode($tool->call(['pattern' => 'hello']), true);

        self::assertCount(1, $result['results']);
        self::assertSame('a.php', $result['results'][0]['file']);
        self::assertSame(2, $result['results'][0]['line']);
    }

    public function testFindsARegexMatch(): void
    {
        $this->createWorkspace();
        file_put_contents($this->root.'/a.txt', "foo123\nbar\n");

        $tool = new FsSearch(new PathGuard(Workspace::open($this->root), new DenyList()), $this->noRipgrep());
        $result = json_decode($tool->call(['pattern' => 'foo\d+', 'is_regex' => true]), true);

        self::assertCount(1, $result['results']);
    }

    /**
     * is_regex is an explicit choice, not sniffed from the pattern's shape — without it, a
     * literal search for something that merely *looks* delimited (starts and ends with the same
     * character) used to be silently reinterpreted as a regex.
     */
    public function testTreatsADelimiterLookingPatternAsALiteralByDefault(): void
    {
        $this->createWorkspace();
        file_put_contents($this->root.'/a.txt', "#TODO#\nsomething else\n");

        $tool = new FsSearch(new PathGuard(Workspace::open($this->root), new DenyList()), $this->noRipgrep());
        $result = json_decode($tool->call(['pattern' => '#TODO#']), true);

        self::assertCount(1, $result['results']);
        self::assertSame('#TODO#', $result['results'][0]['text']);
    }

    public function testRejectsAnInvalidRegex(): void
    {
        $this->createWorkspace();

        $tool = new FsSearch(new PathGuard(Workspace::open($this->root), new DenyList()), $this->noRipgrep());

        $this->expectException(ToolCallException::class);
        $tool->call(['pattern' => '(unclosed', 'is_regex' => true]);
    }

    public function testRespectsAGlobFilter(): void
    {
        $this->createWorkspace();
        file_put_contents($this->root.'/a.php', 'needle');
        file_put_contents($this->root.'/a.txt', 'needle');

        $tool = new FsSearch(new PathGuard(Workspace::open($this->root), new DenyList()), $this->noRipgrep());
        $result = json_decode($tool->call(['pattern' => 'needle', 'glob' => '*.php']), true);

        self::assertCount(1, $result['results']);
        self::assertSame('a.php', $result['results'][0]['file']);
    }

    public function testSkipsIgnoredDirectories(): void
    {
        $this->createWorkspace();
        mkdir($this->root.'/vendor');
        file_put_contents($this->root.'/vendor/lib.php', 'needle');
        file_put_contents($this->root.'/app.php', 'needle');

        $tool = new FsSearch(new PathGuard(Workspace::open($this->root), new DenyList()), $this->noRipgrep());
        $result = json_decode($tool->call(['pattern' => 'needle']), true);

        self::assertSame(['app.php'], array_column($result['results'], 'file'));
    }

    public function testHonoursGitignoreUnlessAskedNotTo(): void
    {
        $this->createWorkspace();
        mkdir($this->root.'/var');
        file_put_contents($this->root.'/.gitignore', "var/\n");
        file_put_contents($this->root.'/var/log.txt', 'needle');
        file_put_contents($this->root.'/app.php', 'needle');

        $tool = new FsSearch(new PathGuard(Workspace::open($this->root), new DenyList()), $this->noRipgrep());

        $default = json_decode($tool->call(['pattern' => 'needle']), true);
        $all = json_decode($tool->call(['pattern' => 'needle', 'include_ignored' => true]), true);

        self::assertSame(['app.php'], array_column($default['results'], 'file'));
        self::assertSame(['app.php', 'var/log.txt'], array_column($all['results'], 'file'));
    }

    public function testRipgrepAndThePhpFallbackSearchTheSameFiles(): void
    {
        $finder = new ExecutableFinder();
        if (null === $finder->find('rg')) {
            self::markTestSkipped('ripgrep is not installed.');
        }

        $this->createWorkspace();
        mkdir($this->root.'/.git');
        mkdir($this->root.'/var');
        mkdir($this->root.'/src');
        file_put_contents($this->root.'/.gitignore', "var/\n");
        file_put_contents($this->root.'/.git/config', 'needle');
        file_put_contents($this->root.'/.hidden', 'needle');
        file_put_contents($this->root.'/var/log.txt', 'needle');
        file_put_contents($this->root.'/src/a.php', 'needle');
        file_put_contents($this->root.'/b.php', 'needle');

        $guard = new PathGuard(Workspace::open($this->root), new DenyList());
        $files = static function (FsSearch $tool, array $arguments): array {
            $files = array_column(json_decode($tool->call(['pattern' => 'needle'] + $arguments), true)['results'], 'file');
            sort($files);

            return $files;
        };

        foreach ([[], ['include_ignored' => true]] as $arguments) {
            self::assertSame(
                $files(new FsSearch($guard, $this->noRipgrep()), $arguments),
                $files(new FsSearch($guard, $finder), $arguments),
            );
        }
    }

    public function testSkipsAFileNotDownloadedYet(): void
    {
        $this->createWorkspace();
        file_put_contents($this->root.'/local.txt', 'needle');
        file_put_contents($this->root.'/cloud.txt', 'needle');

        $tool = new FsSearch(new PathGuard(Workspace::open($this->root), new DenyList()), $this->noRipgrep(), static fn (string $path): bool => 'cloud.txt' === basename($path));
        $result = json_decode($tool->call(['pattern' => 'needle']), true);

        self::assertSame(['local.txt'], array_column($result['results'], 'file'));
    }

    public function testNeverReturnsADenyListedFileEvenWithAMatchingGlob(): void
    {
        $this->createWorkspace();
        file_put_contents($this->root.'/.env', 'SECRET=needle');
        file_put_contents($this->root.'/app.php', 'needle');

        $tool = new FsSearch(new PathGuard(Workspace::open($this->root), new DenyList()), $this->noRipgrep());
        $result = json_decode($tool->call(['pattern' => 'needle', 'glob' => '.env*']), true);

        self::assertSame([], $result['results']);
    }

    public function testNeverDescendsIntoADenyListedDirectory(): void
    {
        $this->createWorkspace();
        mkdir($this->root.'/.ssh');
        file_put_contents($this->root.'/.ssh/id_rsa', 'PRIVATE KEY needle');

        $tool = new FsSearch(new PathGuard(Workspace::open($this->root), new DenyList()), $this->noRipgrep());
        $result = json_decode($tool->call(['pattern' => 'needle']), true);

        self::assertSame([], $result['results']);
    }

    public function testNeverFollowsASymlinkOutOfTheWorkspace(): void
    {
        $this->createWorkspace();
        $outside = sys_get_temp_dir().'/ada-cli-outside-'.bin2hex(random_bytes(4));
        mkdir($outside);
        file_put_contents($outside.'/secret.txt', 'outside needle');
        symlink($outside, $this->root.'/link-to-outside');

        try {
            $tool = new FsSearch(new PathGuard(Workspace::open($this->root), new DenyList()), $this->noRipgrep());
            $result = json_decode($tool->call(['pattern' => 'needle']), true);

            self::assertSame([], $result['results']);
        } finally {
            $this->removeRecursively($outside);
        }
    }

    public function testWithRipgrepNeverReturnsADenyListedFile(): void
    {
        $finder = new ExecutableFinder();
        $ripgrep = $finder->find('rg');
        if (null === $ripgrep) {
            self::markTestSkipped('ripgrep is not installed.');
        }

        $this->createWorkspace();
        file_put_contents($this->root.'/.env', 'SECRET=needle');
        file_put_contents($this->root.'/app.php', 'needle');

        $tool = new FsSearch(new PathGuard(Workspace::open($this->root), new DenyList()), $finder);
        $result = json_decode($tool->call(['pattern' => 'needle']), true);

        self::assertSame(['app.php'], array_column($result['results'], 'file'));
    }

    private function noRipgrep(): ExecutableFinder
    {
        $finder = $this->createStub(ExecutableFinder::class);
        $finder->method('find')->willReturn(null);

        return $finder;
    }

    public function testSearchesASingleFile(): void
    {
        $this->createWorkspace();
        mkdir($this->root.'/src');
        file_put_contents($this->root.'/src/a.php', "one\nNeedle\nthree\n");
        file_put_contents($this->root.'/src/b.php', "needle\n");

        $tool = new FsSearch(new PathGuard(Workspace::open($this->root), new DenyList()), $this->noRipgrep());
        $result = json_decode($tool->call(['pattern' => 'needle', 'path' => 'src/a.php', 'case_insensitive' => true, 'context' => 1]), true);

        self::assertSame([['file' => 'src/a.php', 'line' => 2, 'text' => 'Needle', 'context' => "1: one\n2> Needle\n3: three\n"]], $result['results']);
    }

    public function testResultsAreNamedFromTheWorkspaceRootWhateverTheEngine(): void
    {
        $this->createWorkspace();
        mkdir($this->root.'/src/deep', 0o755, true);
        file_put_contents($this->root.'/src/deep/a.php', "needle\n");
        $guard = new PathGuard(Workspace::open($this->root), new DenyList());

        foreach ([$this->noRipgrep(), new ExecutableFinder()] as $finder) {
            $result = json_decode((new FsSearch($guard, $finder))->call(['pattern' => 'needle', 'path' => 'src']), true);

            self::assertSame('src/deep/a.php', $result['results'][0]['file']);
        }
    }

    public function testSearchesHiddenFilesWhateverTheEngine(): void
    {
        $this->createWorkspace();
        mkdir($this->root.'/.github');
        file_put_contents($this->root.'/.github/ci.yml', "name: ci\n");
        $guard = new PathGuard(Workspace::open($this->root), new DenyList());

        foreach ([$this->noRipgrep(), new ExecutableFinder()] as $finder) {
            $tool = new FsSearch($guard, $finder);

            self::assertSame('.github/ci.yml', json_decode($tool->call(['pattern' => 'name: ci']), true)['results'][0]['file']);
            self::assertSame('.github/ci.yml', json_decode($tool->call(['pattern' => 'name', 'glob' => '.github/*.yml']), true)['results'][0]['file']);
            self::assertSame([], json_decode($tool->call(['pattern' => 'name', 'glob' => 'docs/*.yml']), true)['results']);
        }
    }

    public function testAPatternRipgrepRefusesIsAnsweredByThePhpEngine(): void
    {
        $this->createWorkspace();
        file_put_contents($this->root.'/a.php', "add(1)\nadd\n");

        $tool = new FsSearch(new PathGuard(Workspace::open($this->root), new DenyList()));
        $result = json_decode($tool->call(['pattern' => 'add(?=\()', 'is_regex' => true]), true);

        self::assertSame([1], array_column($result['results'], 'line'));
    }

    public function testAnInvalidRegexSaysWhyWhateverTheEngine(): void
    {
        $this->createWorkspace();

        $this->expectException(ToolCallException::class);
        $this->expectExceptionMessage('missing closing parenthesis');
        (new FsSearch(new PathGuard(Workspace::open($this->root), new DenyList())))->call(['pattern' => 'add(', 'is_regex' => true]);
    }

    public function testAVeryLongLineIsCut(): void
    {
        $this->createWorkspace();
        file_put_contents($this->root.'/min.js', 'needle'.str_repeat('x', 5000)."\n");

        $tool = new FsSearch(new PathGuard(Workspace::open($this->root), new DenyList()), $this->noRipgrep());
        $text = json_decode($tool->call(['pattern' => 'needle']), true)['results'][0]['text'];

        self::assertLessThan(450, mb_strlen($text));
        self::assertStringEndsWith('[…]', $text);
    }
}

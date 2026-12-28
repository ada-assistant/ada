<?php

declare(strict_types=1);

namespace Ada\Cli\Tests\Tool;

use Ada\Cli\Policy\DenyList;
use Ada\Cli\Policy\PathGuard;
use Ada\Cli\Policy\Workspace;
use Ada\Cli\Tool\FsGlob;
use Ada\Cli\Tool\ToolCallException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class FsGlobTest extends TestCase
{
    use WorkspaceFixtureTrait;

    /**
     * @return iterable<string, array{string, list<string>}>
     */
    public static function patterns(): iterable
    {
        yield 'any depth' => ['**/*Test.php', ['src/Deep/FooTest.php', 'src/FooTest.php', 'tests/BarTest.php']];
        yield 'one directory only' => ['src/*.php', ['src/Foo.php', 'src/FooTest.php']];
        yield 'under a directory' => ['src/**/*.php', ['src/Deep/FooTest.php', 'src/Foo.php', 'src/FooTest.php']];
        yield 'alternatives' => ['**/*.{md,txt}', ['README.md', 'notes.txt']];
        yield 'single character' => ['src/Fo?.php', ['src/Foo.php']];
        yield 'at the root' => ['*.md', ['README.md']];
    }

    /**
     * @param list<string> $expected
     */
    #[DataProvider('patterns')]
    public function testMatchesGlobPatterns(string $pattern, array $expected): void
    {
        $tool = $this->tool();

        $result = json_decode($tool->call(['pattern' => $pattern]), true);

        self::assertSame($expected, $result['files']);
        self::assertFalse($result['truncated']);
    }

    public function testSkipsIgnoredDirectoriesSymlinksAndDeniedFiles(): void
    {
        $tool = $this->tool();
        mkdir($this->root.'/vendor');
        file_put_contents($this->root.'/vendor/Lib.php', '');
        mkdir($this->root.'/node_modules');
        file_put_contents($this->root.'/node_modules/x.php', '');
        file_put_contents($this->root.'/.env', 'SECRET=1');
        symlink($this->root.'/src/Foo.php', $this->root.'/src/Link.php');

        $files = json_decode($tool->call(['pattern' => '**/*']), true)['files'];

        self::assertNotContains('vendor/Lib.php', $files);
        self::assertNotContains('node_modules/x.php', $files);
        self::assertNotContains('.env', $files);
        self::assertNotContains('src/Link.php', $files);
        self::assertContains('src/Foo.php', $files);
    }

    public function testHonoursGitignoreUnlessAskedNotTo(): void
    {
        $tool = $this->tool();
        mkdir($this->root.'/var');
        file_put_contents($this->root.'/var/cache.php', '');
        file_put_contents($this->root.'/.gitignore', "var/\n");

        $default = json_decode($tool->call(['pattern' => '**/*.php']), true);
        $all = json_decode($tool->call(['pattern' => '**/*.php', 'include_ignored' => true]), true);

        self::assertNotContains('var/cache.php', $default['files']);
        self::assertSame(1, $default['ignored_skipped']);
        self::assertContains('var/cache.php', $all['files']);
        self::assertSame(0, $all['ignored_skipped']);
    }

    public function testFindsFilesInHiddenDirectories(): void
    {
        $tool = $this->tool();
        mkdir($this->root.'/.github');
        file_put_contents($this->root.'/.github/ci.yml', '');
        mkdir($this->root.'/.git');
        file_put_contents($this->root.'/.git/HEAD', '');

        $files = json_decode($tool->call(['pattern' => '**/*.yml']), true)['files'];

        self::assertSame(['.github/ci.yml'], $files);
    }

    public function testSearchesFromASubdirectory(): void
    {
        $tool = $this->tool();

        $result = json_decode($tool->call(['pattern' => '*.php', 'path' => 'src']), true);

        self::assertSame(['src/Foo.php', 'src/FooTest.php'], $result['files']);
    }

    public function testStopsAtTheLimitAndSaysSo(): void
    {
        $tool = $this->tool();

        $result = json_decode($tool->call(['pattern' => '**/*.php', 'max_results' => 2]), true);

        self::assertCount(2, $result['files']);
        self::assertTrue($result['truncated']);
    }

    public function testPagesAreStableAndTheTotalIsKnown(): void
    {
        $tool = $this->tool();

        $all = json_decode($tool->call(['pattern' => '**/*.php']), true);
        $first = json_decode($tool->call(['pattern' => '**/*.php', 'max_results' => 2]), true);
        $second = json_decode($tool->call(['pattern' => '**/*.php', 'max_results' => 2, 'offset' => $first['next_offset']]), true);

        self::assertSame($all['total'], $first['total']);
        self::assertSame(2, $first['next_offset']);
        self::assertSame($all['files'], array_merge($first['files'], $second['files'], json_decode($tool->call(['pattern' => '**/*.php', 'max_results' => 2, 'offset' => 4]), true)['files']));
        self::assertNull($all['next_offset']);
    }

    public function testRejectsAnEmptyPatternAndAFilePath(): void
    {
        $tool = $this->tool();

        foreach ([['pattern' => ' '], ['pattern' => '*', 'path' => 'README.md']] as $arguments) {
            try {
                $tool->call($arguments);
                self::fail('Expected a refusal.');
            } catch (ToolCallException) {
            }
        }

        self::assertTrue($tool->readOnly());
    }

    private function tool(): FsGlob
    {
        $this->createWorkspace();
        mkdir($this->root.'/src/Deep', recursive: true);
        mkdir($this->root.'/tests');
        foreach (['src/Foo.php', 'src/FooTest.php', 'src/Deep/FooTest.php', 'tests/BarTest.php', 'README.md', 'notes.txt'] as $file) {
            file_put_contents($this->root.'/'.$file, '');
        }

        return new FsGlob(new PathGuard(Workspace::open($this->root), new DenyList()));
    }

    public function testResultsAreNamedFromTheWorkspaceRoot(): void
    {
        $this->createWorkspace();
        mkdir($this->root.'/src/deep', 0o755, true);
        touch($this->root.'/src/deep/a.php');

        $tool = new FsGlob(new PathGuard(Workspace::open($this->root), new DenyList()));

        self::assertSame(['src/deep/a.php'], json_decode($tool->call(['pattern' => '**/*.php', 'path' => 'src']), true)['files']);
        self::assertSame(['src/deep/a.php'], json_decode($tool->call(['pattern' => '**/*.php']), true)['files']);
    }
}

<?php

declare(strict_types=1);

namespace Ada\Cli\Tests\Tool\Walk;

use Ada\Cli\Tests\Tool\WorkspaceFixtureTrait;
use Ada\Cli\Tool\Walk\IgnoreRules;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class IgnoreRulesTest extends TestCase
{
    use WorkspaceFixtureTrait;

    /**
     * @return iterable<string, array{string, string, bool, bool}>
     */
    public static function cases(): iterable
    {
        yield 'basename at any depth' => ["*.log\n", 'a/b/debug.log', false, true];
        yield 'directory only matches a directory' => ["build/\n", 'build', true, true];
        yield 'directory only skips a file' => ["build/\n", 'build', false, false];
        yield 'anchored to the root' => ["/dist\n", 'dist', true, true];
        yield 'anchored does not match deeper' => ["/dist\n", 'a/dist', true, false];
        yield 'a slash in the middle anchors' => ["docs/_build\n", 'docs/_build', true, true];
        yield 'a slash in the middle does not match deeper' => ["docs/_build\n", 'x/docs/_build', true, false];
        yield 'negation' => ["*.log\n!keep.log\n", 'keep.log', false, false];
        yield 'last rule wins' => ["!keep.log\n*.log\n", 'keep.log', false, true];
        yield 'double star prefix' => ["**/cache\n", 'a/b/cache', true, true];
        yield 'double star in the middle' => ["a/**/z\n", 'a/b/c/z', false, true];
        yield 'double star in the middle matches no directory' => ["a/**/z\n", 'a/z', false, true];
        yield 'single star stays in a directory' => ["a/*.txt\n", 'a/b/c.txt', false, false];
        yield 'question mark' => ["file?.txt\n", 'file1.txt', false, true];
        yield 'character class' => ["file[0-9].txt\n", 'file7.txt', false, true];
        yield 'negated character class' => ["file[!0-9].txt\n", 'file7.txt', false, false];
        yield 'comment' => ["# *.log\n", 'a.log', false, false];
        yield 'escaped hash' => ["\\#notes\n", '#notes', false, true];
        yield 'escaped bang' => ["\\!important\n", '!important', false, true];
        yield 'blank lines' => ["\n\n", 'a.log', false, false];
        yield 'crlf line endings' => ["*.log\r\n", 'a.log', false, true];
        yield 'trailing spaces dropped' => ["*.log   \n", 'a.log', false, true];
    }

    #[DataProvider('cases')]
    public function testFollowsGitignoreSemantics(string $gitignore, string $path, bool $isDirectory, bool $ignored): void
    {
        $this->createWorkspace();
        file_put_contents($this->root.'/.gitignore', $gitignore);

        $rules = IgnoreRules::forDirectory($this->root, $this->root);

        self::assertSame($ignored, $rules->ignores($path, $isDirectory));
    }

    public function testFallsBackToDependencyDirectoriesWithoutAnyIgnoreFile(): void
    {
        $this->createWorkspace();

        $rules = IgnoreRules::forDirectory($this->root, $this->root);

        self::assertTrue($rules->ignores('vendor', true));
        self::assertTrue($rules->ignores('node_modules', true));
        self::assertFalse($rules->ignores('src', true));
    }

    public function testAnIgnoreFileReplacesTheFallback(): void
    {
        $this->createWorkspace();
        file_put_contents($this->root.'/.gitignore', "var/\n");

        $rules = IgnoreRules::forDirectory($this->root, $this->root);

        self::assertFalse($rules->ignores('vendor', true));
        self::assertTrue($rules->ignores('var', true));
    }

    public function testReadsGitInfoExclude(): void
    {
        $this->createWorkspace();
        mkdir($this->root.'/.git/info', recursive: true);
        file_put_contents($this->root.'/.git/info/exclude', "scratch.md\n");

        self::assertTrue(IgnoreRules::forDirectory($this->root, $this->root)->ignores('scratch.md', false));
    }

    public function testANestedFileAppliesOnlyBelowItsDirectoryAndWinsOverTheRoot(): void
    {
        $this->createWorkspace();
        mkdir($this->root.'/api');
        file_put_contents($this->root.'/.gitignore', "*.log\n");
        file_put_contents($this->root.'/api/.gitignore', "!*.log\n/var/\n");

        $rules = IgnoreRules::forDirectory($this->root, $this->root)->descend($this->root.'/api', 'api');

        self::assertFalse($rules->ignores('api/a.log', false));
        self::assertTrue($rules->ignores('b.log', false));
        self::assertTrue($rules->ignores('api/var', true));
        self::assertFalse($rules->ignores('var', true));
    }

    public function testRulesAboveAStartingDirectoryStillApply(): void
    {
        $this->createWorkspace();
        mkdir($this->root.'/api/src', recursive: true);
        file_put_contents($this->root.'/api/.gitignore', "*.tmp\n");

        $rules = IgnoreRules::forDirectory($this->root, $this->root.'/api/src');

        self::assertTrue($rules->ignores('api/src/x.tmp', false));
    }

    public function testASymlinkedIgnoreFileIsNotRead(): void
    {
        $this->createWorkspace();
        file_put_contents($this->root.'/real', "*.log\n");
        symlink($this->root.'/real', $this->root.'/.gitignore');

        $rules = IgnoreRules::forDirectory($this->root, $this->root);

        self::assertFalse($rules->ignores('a.log', false));
    }
}

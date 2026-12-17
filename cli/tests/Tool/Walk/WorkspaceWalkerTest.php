<?php

declare(strict_types=1);

namespace Ada\Cli\Tests\Tool\Walk;

use Ada\Cli\Policy\DenyList;
use Ada\Cli\Policy\PathGuard;
use Ada\Cli\Policy\Workspace;
use Ada\Cli\Tests\Tool\WorkspaceFixtureTrait;
use Ada\Cli\Tool\Walk\WalkOptions;
use Ada\Cli\Tool\Walk\WorkspaceWalker;
use PHPUnit\Framework\TestCase;

final class WorkspaceWalkerTest extends TestCase
{
    use WorkspaceFixtureTrait;

    public function testVisitsEntriesDepthFirstInSortedOrder(): void
    {
        $this->workspace(['b.txt', 'a/z.txt', 'a/y/deep.txt', 'c.txt']);

        self::assertSame(['a', 'a/y', 'a/y/deep.txt', 'a/z.txt', 'b.txt', 'c.txt'], $this->walk(new WalkOptions())['seen']);
    }

    public function testADirectoryItCannotOpenIsSkippedWithoutAnyPhpWarning(): void
    {
        if (0 === posix_geteuid()) {
            self::markTestSkipped('root opens any directory');
        }

        $this->workspace(['a.txt', 'locked/x.txt', 'z.txt']);
        chmod($this->root.'/locked', 0o000);

        // PHPUnit narrows error_reporting; with everything on, only an `@` keeps a warning out of the handler
        $previousLevel = error_reporting(\E_ALL);
        $warnings = [];
        set_error_handler(static function (int $level, string $message) use (&$warnings): bool {
            // what `@` silences is no longer reported, as PHP's own handler does
            if (0 !== (error_reporting() & $level)) {
                $warnings[] = $message;
            }

            return true;
        });

        try {
            $seen = $this->walk(new WalkOptions())['seen'];
        } finally {
            restore_error_handler();
            error_reporting($previousLevel);
            chmod($this->root.'/locked', 0o755);
        }

        self::assertSame(['a.txt', 'locked', 'z.txt'], $seen);
        self::assertSame([], $warnings, 'a warning would be written over the terminal UI');
    }

    public function testHonoursTheMaximumDepth(): void
    {
        $this->workspace(['a/b/c.txt', 'top.txt']);

        self::assertSame(['a', 'top.txt'], $this->walk(new WalkOptions(maxDepth: 1))['seen']);
        self::assertSame(['a', 'a/b', 'top.txt'], $this->walk(new WalkOptions(maxDepth: 2))['seen']);
    }

    public function testHiddenEntriesNeedAnOptInButGitIsNeverEntered(): void
    {
        $this->workspace(['.github/ci.yml', '.git/config', 'a.txt']);

        self::assertSame(['a.txt'], $this->walk(new WalkOptions())['seen']);
        self::assertSame(['.github', '.github/ci.yml', 'a.txt'], $this->walk(new WalkOptions(includeHidden: true))['seen']);
    }

    public function testSkipsWhatGitignoreExcludesAndCountsIt(): void
    {
        $this->workspace(['.gitignore', 'var/cache/x', 'keep.txt', 'debug.log']);
        file_put_contents($this->root.'/.gitignore', "var/\n*.log\n");

        $walk = $this->walk(new WalkOptions());

        self::assertSame(['keep.txt'], $walk['seen']);
        self::assertSame(2, $walk['skipped']);
        self::assertSame(['debug.log', 'keep.txt', 'var', 'var/cache', 'var/cache/x'], $this->walk(new WalkOptions(includeIgnored: true))['seen']);
    }

    public function testAStartingDirectoryThatIsIgnoredIsStillWalked(): void
    {
        $this->workspace(['vendor/lib.php', 'vendor/nested/deep.php']);
        file_put_contents($this->root.'/.gitignore', "vendor/\n");

        $walk = $this->walk(new WalkOptions(), 'vendor');

        self::assertSame(['lib.php', 'nested', 'nested/deep.php'], $walk['seen']);
    }

    public function testNeverListsADeniedPathOrFollowsASymlink(): void
    {
        $this->workspace(['secret/key.txt', 'ok.txt', 'real/inside.txt']);
        file_put_contents($this->root.'/.env', 'SECRET=1');
        symlink($this->root.'/real', $this->root.'/link');
        file_put_contents($this->root.'/.gitignore', '');

        $seen = $this->walk(new WalkOptions(includeHidden: true), '.', ['secret/'])['seen'];

        self::assertNotContains('.env', $seen);
        self::assertNotContains('link', $seen);
        self::assertNotContains('link/inside.txt', $seen);
        self::assertContains('ok.txt', $seen);
    }

    public function testStopsWhenTheVisitorSaysSo(): void
    {
        $this->workspace(['a.txt', 'b.txt', 'c.txt']);
        $count = 0;

        (new WorkspaceWalker($this->guard()))->walk($this->root, new WalkOptions(), static function () use (&$count): bool {
            return ++$count < 2;
        });

        self::assertSame(2, $count);
    }

    /**
     * @param list<string> $files
     */
    private function workspace(array $files): void
    {
        $this->createWorkspace();
        foreach ($files as $file) {
            @mkdir(\dirname($this->root.'/'.$file), recursive: true);
            file_put_contents($this->root.'/'.$file, '');
        }
    }

    /**
     * @param list<string> $denied
     */
    private function guard(array $denied = []): PathGuard
    {
        return new PathGuard(Workspace::open($this->root), new DenyList($denied));
    }

    /**
     * @param list<string> $denied
     *
     * @return array{seen: list<string>, skipped: int}
     */
    private function walk(WalkOptions $options, string $from = '.', array $denied = []): array
    {
        $guard = $this->guard($denied);
        $seen = [];
        $skipped = (new WorkspaceWalker($guard))->walk($guard->resolve($from), $options, static function (string $absolute, string $relative) use (&$seen): bool {
            $seen[] = $relative;

            return true;
        });

        return ['seen' => $seen, 'skipped' => $skipped];
    }
}

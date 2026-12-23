<?php

declare(strict_types=1);

namespace Ada\Cli\Tests\Tool;

use Ada\Cli\Policy\DenyList;
use Ada\Cli\Policy\PathGuard;
use Ada\Cli\Policy\PathRefusedException;
use Ada\Cli\Policy\Workspace;
use Ada\Cli\Tool\FsDelete;
use Ada\Cli\Tool\ToolCallException;
use Ada\Cli\Tool\Trash;
use PHPUnit\Framework\Attributes\After;
use PHPUnit\Framework\TestCase;

final class FsDeleteTest extends TestCase
{
    use WorkspaceFixtureTrait;

    public function testDeletesAFile(): void
    {
        $tool = $this->tool();
        file_put_contents($this->root.'/a.txt', 'a');

        $result = json_decode($tool->call(['path' => 'a.txt', 'permanent' => true]), true);

        self::assertSame(['path' => 'a.txt', 'deleted' => 1], $result);
        self::assertFileDoesNotExist($this->root.'/a.txt');
    }

    public function testDeletesAnEmptyDirectoryButNotANonEmptyOneWithoutRecursive(): void
    {
        $tool = $this->tool();
        mkdir($this->root.'/empty');
        mkdir($this->root.'/full');
        file_put_contents($this->root.'/full/a.txt', 'a');

        $tool->call(['path' => 'empty', 'permanent' => true]);
        self::assertDirectoryDoesNotExist($this->root.'/empty');

        try {
            $tool->call(['path' => 'full', 'permanent' => true]);
            self::fail('Expected a ToolCallException.');
        } catch (ToolCallException $e) {
            self::assertStringContainsString('recursive=true', $e->getMessage());
            self::assertFileExists($this->root.'/full/a.txt');
        }
    }

    public function testRecursiveRemovesTheTreeHiddenAndIgnoredFilesIncluded(): void
    {
        $tool = $this->tool();
        mkdir($this->root.'/dir/sub', 0777, true);
        file_put_contents($this->root.'/dir/a.txt', 'a');
        file_put_contents($this->root.'/dir/.hidden', 'h');
        file_put_contents($this->root.'/dir/sub/b.txt', 'b');
        file_put_contents($this->root.'/.gitignore', "dir/\n");

        $result = json_decode($tool->call(['path' => 'dir', 'recursive' => true, 'permanent' => true]), true);

        self::assertSame(5, $result['deleted']);
        self::assertDirectoryDoesNotExist($this->root.'/dir');
    }

    public function testRecursiveIsCappedAndLeavesEverythingInPlace(): void
    {
        $tool = $this->tool();
        mkdir($this->root.'/big');
        for ($i = 0; $i < FsDelete::MAX_ENTRIES; ++$i) {
            file_put_contents($this->root.'/big/f'.$i.'.txt', 'x');
        }

        try {
            $tool->call(['path' => 'big', 'recursive' => true, 'permanent' => true]);
            self::fail('Expected a ToolCallException.');
        } catch (ToolCallException $e) {
            self::assertStringContainsString('shell_run', $e->getMessage());
        }

        self::assertCount(FsDelete::MAX_ENTRIES, glob($this->root.'/big/*') ?: []);
    }

    public function testASymlinkInsideATreeIsRemovedAsALinkNeverFollowed(): void
    {
        $tool = $this->tool();
        $outside = $this->root.'-outside';
        mkdir($outside);
        file_put_contents($outside.'/keep.txt', 'keep');
        mkdir($this->root.'/dir');
        symlink($outside, $this->root.'/dir/link');

        try {
            $result = json_decode($tool->call(['path' => 'dir', 'recursive' => true, 'permanent' => true]), true);

            self::assertSame(2, $result['deleted']);
            self::assertFileExists($outside.'/keep.txt');
            self::assertDirectoryDoesNotExist($this->root.'/dir');
        } finally {
            @unlink($outside.'/keep.txt');
            @rmdir($outside);
        }
    }

    public function testADirectoryHoldingAProtectedPathIsRefusedWhole(): void
    {
        $tool = $this->tool();
        mkdir($this->root.'/dir');
        file_put_contents($this->root.'/dir/a.txt', 'a');
        file_put_contents($this->root.'/dir/.env', 'SECRET=1');

        try {
            $tool->call(['path' => 'dir', 'recursive' => true, 'permanent' => true]);
            self::fail('Expected a ToolCallException.');
        } catch (ToolCallException) {
            self::assertFileExists($this->root.'/dir/a.txt');
            self::assertFileExists($this->root.'/dir/.env');
        }
    }

    public function testRefusesADeniedPathAnOutsidePathTheRootAndAMissingPath(): void
    {
        $tool = $this->tool();
        file_put_contents($this->root.'/.env', 'SECRET=1');

        foreach (['.env', '../x'] as $path) {
            try {
                $tool->call(['path' => $path, 'permanent' => true]);
                self::fail(\sprintf('"%s" must be refused.', $path));
            } catch (PathRefusedException) {
            }
        }

        foreach (['.', 'nope'] as $path) {
            try {
                $tool->call(['path' => $path, 'recursive' => true, 'permanent' => true]);
                self::fail(\sprintf('"%s" must be refused.', $path));
            } catch (ToolCallException) {
            }
        }

        self::assertFileExists($this->root.'/.env');
    }

    public function testByDefaultAnItemGoesToTheTrashAndNothingIsDeleted(): void
    {
        $tool = $this->tool(true);
        mkdir($this->root.'/dir/sub', 0777, true);
        file_put_contents($this->root.'/dir/sub/a.txt', 'a');
        file_put_contents($this->root.'/solo.txt', 's');

        $file = json_decode($tool->call(['path' => 'solo.txt']), true);
        $dir = json_decode($tool->call(['path' => 'dir', 'recursive' => true]), true);

        self::assertSame(['path' => 'solo.txt', 'deleted' => 1, 'trashed' => true], $file);
        self::assertSame(3, $dir['deleted']);
        self::assertFileDoesNotExist($this->root.'/solo.txt');
        self::assertSame('s', file_get_contents($this->root.'-trash/files/solo.txt'));
        self::assertSame('a', file_get_contents($this->root.'-trash/files/dir/sub/a.txt'));
    }

    public function testWithoutATrashItAsksForPermanentAndDeletesNothing(): void
    {
        $tool = $this->tool();
        file_put_contents($this->root.'/a.txt', 'a');

        try {
            $tool->call(['path' => 'a.txt']);
            self::fail('Expected a ToolCallException.');
        } catch (ToolCallException $e) {
            self::assertStringContainsString('permanent=true', $e->getMessage());
            self::assertFileExists($this->root.'/a.txt');
        }
    }

    public function testANonEmptyDirectoryStillNeedsRecursiveForTheTrash(): void
    {
        $tool = $this->tool(true);
        mkdir($this->root.'/full');
        file_put_contents($this->root.'/full/a.txt', 'a');

        $this->expectException(ToolCallException::class);
        $tool->call(['path' => 'full']);
    }

    public function testTheTrashLiftsTheTwoHundredEntriesCap(): void
    {
        $tool = $this->tool(true);
        mkdir($this->root.'/big');
        for ($i = 0; $i < FsDelete::MAX_ENTRIES + 50; ++$i) {
            file_put_contents($this->root.'/big/f'.$i.'.txt', 'x');
        }

        $result = json_decode($tool->call(['path' => 'big', 'recursive' => true]), true);

        self::assertSame(FsDelete::MAX_ENTRIES + 51, $result['deleted']);
        self::assertDirectoryDoesNotExist($this->root.'/big');
    }

    public function testABatchOfPathsGoesToTheTrashTogether(): void
    {
        $tool = $this->tool(true);
        file_put_contents($this->root.'/a.txt', 'a');
        mkdir($this->root.'/d');
        file_put_contents($this->root.'/d/a.txt', 'da');

        $result = json_decode($tool->call(['paths' => ['a.txt', 'd/a.txt']]), true);

        self::assertSame(['paths' => 2, 'deleted' => 2, 'trashed' => true], $result);
        self::assertSame('a', file_get_contents($this->root.'-trash/files/a.txt'));
        self::assertSame('da', file_get_contents($this->root.'-trash/files/a 2.txt'));
    }

    public function testOneBadPathInABatchDeletesNothing(): void
    {
        $tool = $this->tool(true);
        file_put_contents($this->root.'/a.txt', 'a');
        file_put_contents($this->root.'/.env', 'S=1');
        mkdir($this->root.'/full');
        file_put_contents($this->root.'/full/x', 'x');
        mkdir($this->root.'/prot');
        file_put_contents($this->root.'/prot/.env', 'S=1');

        foreach ([['a.txt', 'missing'], ['a.txt', '.env'], ['a.txt', 'full'], ['a.txt', 'a.txt'], ['a.txt', 'prot'], []] as $paths) {
            foreach ([false, true] as $permanent) {
                try {
                    $tool->call(['paths' => $paths, 'recursive' => 'prot' === ($paths[1] ?? ''), 'permanent' => $permanent]);
                    self::fail('The call must be refused.');
                } catch (PathRefusedException|ToolCallException) {
                    self::assertFileExists($this->root.'/a.txt');
                    self::assertFileExists($this->root.'/prot/.env');
                }
            }
        }
    }

    public function testAPathInsideAnotherPathOfTheSameCallIsRefused(): void
    {
        $tool = $this->tool(true);
        mkdir($this->root.'/d');
        file_put_contents($this->root.'/d/x', 'x');

        try {
            $tool->call(['paths' => ['d', 'd/x'], 'recursive' => true]);
            self::fail('The call must be refused.');
        } catch (ToolCallException $e) {
            self::assertStringContainsString('inside another path', $e->getMessage());
            self::assertFileExists($this->root.'/d/x');
        }
    }

    public function testRefusesPathAndPathsTogetherAndTooManyPaths(): void
    {
        $tool = $this->tool(true);

        foreach ([['path' => 'a', 'paths' => ['b']], ['paths' => array_fill(0, FsDelete::MAX_PATHS + 1, 'a')], ['paths' => [1]]] as $arguments) {
            try {
                $tool->call($arguments);
                self::fail('The call must be refused.');
            } catch (ToolCallException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testASymlinkGoesToTheTrashAsALinkAndItsTargetStays(): void
    {
        $tool = $this->tool(true);
        file_put_contents($this->root.'/real.txt', 'r');
        symlink($this->root.'/real.txt', $this->root.'/link');

        $tool->call(['path' => 'link']);

        self::assertFileExists($this->root.'/real.txt');
        self::assertFalse(is_link($this->root.'/link'));
        self::assertTrue(is_link($this->root.'-trash/files/link'));
    }

    public function testAPermanentDeleteOfASymlinkRemovesTheLinkNotItsTarget(): void
    {
        $tool = $this->tool();
        file_put_contents($this->root.'/real.txt', 'r');
        symlink($this->root.'/real.txt', $this->root.'/link');

        $tool->call(['path' => 'link', 'permanent' => true]);

        self::assertFileExists($this->root.'/real.txt');
        self::assertFalse(is_link($this->root.'/link'));
    }

    public function testAPermanentBatchReallyDeletes(): void
    {
        $tool = $this->tool();
        file_put_contents($this->root.'/a.txt', 'a');
        file_put_contents($this->root.'/b.txt', 'b');

        $result = json_decode($tool->call(['paths' => ['a.txt', 'b.txt'], 'permanent' => true]), true);

        self::assertSame(['paths' => 2, 'deleted' => 2], $result);
        self::assertFileDoesNotExist($this->root.'/a.txt');
        self::assertFileDoesNotExist($this->root.'/b.txt');
    }

    public function testASnapshotForTheTrashKeepsNoContent(): void
    {
        $tool = $this->tool(true);
        file_put_contents($this->root.'/a.txt', str_repeat('x', 3_000_000));

        $entries = $tool->snapshot(['path' => 'a.txt']);

        self::assertCount(1, $entries);
        self::assertSame(0, $entries[0]->bytes());
        self::assertSame(['a.txt'], $entries[0]->files());
    }

    public function testAPermanentBatchKeepsWhatEveryPathHeld(): void
    {
        $tool = $this->tool();
        file_put_contents($this->root.'/a.txt', 'alpha');
        file_put_contents($this->root.'/b.txt', 'beta');

        $entries = $tool->snapshot(['paths' => ['a.txt', 'b.txt', 'missing.txt'], 'permanent' => true]);

        self::assertCount(2, $entries);
        self::assertSame(['a.txt'], $entries[0]->files());
        self::assertSame(['b.txt'], $entries[1]->files());
        self::assertSame(9, $entries[0]->bytes() + $entries[1]->bytes());
    }

    public function testTheToolIsNeverReadOnly(): void
    {
        self::assertFalse($this->tool()->readOnly());
    }

    private function tool(bool $withTrash = false): FsDelete
    {
        $this->createWorkspace();
        $trash = $withTrash ? Trash::at($this->root.'-trash/files', $this->root.'-trash/info') : null;

        return new FsDelete(new PathGuard(Workspace::open($this->root), new DenyList()), $trash);
    }

    #[After]
    protected function removeTrash(): void
    {
        if (isset($this->root)) {
            $this->removeRecursively($this->root.'-trash');
        }
    }
}

<?php

declare(strict_types=1);

namespace Ada\Cli\Tests\Tool;

use Ada\Cli\Policy\DenyList;
use Ada\Cli\Policy\PathGuard;
use Ada\Cli\Policy\PathRefusedException;
use Ada\Cli\Policy\Workspace;
use Ada\Cli\Tool\FsMove;
use Ada\Cli\Tool\ToolCallException;
use PHPUnit\Framework\TestCase;

final class FsMoveTest extends TestCase
{
    use WorkspaceFixtureTrait;

    public function testMovesAFile(): void
    {
        $tool = $this->tool();
        file_put_contents($this->root.'/a.txt', 'a');

        $result = json_decode($tool->call(['from' => 'a.txt', 'to' => 'b.txt']), true);

        self::assertSame(['from' => 'a.txt', 'to' => 'b.txt', 'kind' => 'file'], $result);
        self::assertFileDoesNotExist($this->root.'/a.txt');
        self::assertSame('a', file_get_contents($this->root.'/b.txt'));
    }

    public function testASymlinkIsNotMovedNorWhatItPointsAt(): void
    {
        $tool = $this->tool();
        file_put_contents($this->root.'/real.txt', 'a');
        symlink($this->root.'/real.txt', $this->root.'/link.txt');

        try {
            $tool->call(['from' => 'link.txt', 'to' => 'b.txt']);
            self::fail('Expected a ToolCallException.');
        } catch (ToolCallException $e) {
            self::assertStringContainsString('symlink', $e->getMessage());
        }

        self::assertFileExists($this->root.'/real.txt');
        self::assertTrue(is_link($this->root.'/link.txt'));
        self::assertFileDoesNotExist($this->root.'/b.txt');
    }

    public function testMovesADirectoryWithItsContent(): void
    {
        $tool = $this->tool();
        mkdir($this->root.'/src');
        file_put_contents($this->root.'/src/a.txt', 'a');

        $result = json_decode($tool->call(['from' => 'src', 'to' => 'lib']), true);

        self::assertSame('directory', $result['kind']);
        self::assertSame('a', file_get_contents($this->root.'/lib/a.txt'));
    }

    public function testRefusesToReplaceAnExistingFileUnlessAskedTo(): void
    {
        $tool = $this->tool();
        file_put_contents($this->root.'/a.txt', 'a');
        file_put_contents($this->root.'/b.txt', 'b');

        try {
            $tool->call(['from' => 'a.txt', 'to' => 'b.txt']);
            self::fail('Expected a ToolCallException.');
        } catch (ToolCallException $e) {
            self::assertStringContainsString('already exists', $e->getMessage());
            self::assertSame('b', file_get_contents($this->root.'/b.txt'));
        }

        $tool->call(['from' => 'a.txt', 'to' => 'b.txt', 'overwrite' => true]);

        self::assertSame('a', file_get_contents($this->root.'/b.txt'));
        self::assertFileDoesNotExist($this->root.'/a.txt');
    }

    public function testOverwriteNeverReplacesADirectory(): void
    {
        $tool = $this->tool();
        file_put_contents($this->root.'/a.txt', 'a');
        mkdir($this->root.'/dir');

        $this->expectException(ToolCallException::class);
        $tool->call(['from' => 'a.txt', 'to' => 'dir', 'overwrite' => true]);
    }

    public function testParentDirectoriesAreCreatedOnlyOnRequest(): void
    {
        $tool = $this->tool();
        file_put_contents($this->root.'/a.txt', 'a');

        try {
            $tool->call(['from' => 'a.txt', 'to' => 'deep/er/a.txt']);
            self::fail('Expected a ToolCallException.');
        } catch (ToolCallException $e) {
            self::assertStringContainsString('create_dirs', $e->getMessage());
        }

        $tool->call(['from' => 'a.txt', 'to' => 'deep/er/a.txt', 'create_dirs' => true]);

        self::assertSame('a', file_get_contents($this->root.'/deep/er/a.txt'));
    }

    public function testBothEndsStayInsideTheRoot(): void
    {
        $tool = $this->tool();
        file_put_contents($this->root.'/a.txt', 'a');

        foreach ([['a.txt', '../out.txt'], ['../a.txt', 'b.txt']] as [$from, $to]) {
            try {
                $tool->call(['from' => $from, 'to' => $to]);
                self::fail('A path outside the root must be refused.');
            } catch (PathRefusedException) {
                self::assertFileExists($this->root.'/a.txt');
            }
        }
    }

    public function testTheDestinationIsHeldToTheDenyList(): void
    {
        $tool = $this->tool();
        file_put_contents($this->root.'/a.txt', 'a');

        $this->expectException(PathRefusedException::class);
        $tool->call(['from' => 'a.txt', 'to' => '.env']);
    }

    public function testAFolderIsNotMovedOutOfThePathThatProtectsItsFiles(): void
    {
        $tool = $this->tool();
        mkdir($this->root.'/.git/hooks', 0o700, true);
        file_put_contents($this->root.'/.git/config', '[core]');
        mkdir($this->root.'/app');
        file_put_contents($this->root.'/app/.env', 'A=1');

        try {
            $tool->call(['from' => '.git', 'to' => 'g']);
            self::fail('Expected a ToolCallException.');
        } catch (ToolCallException $e) {
            self::assertStringContainsString('protected', $e->getMessage());
        }
        self::assertFileExists($this->root.'/.git/config');

        try {
            $tool->call(['moves' => [['from' => '.git', 'to' => 'g']]]);
            self::fail('Expected a ToolCallException.');
        } catch (ToolCallException $e) {
            self::assertStringContainsString('protected', $e->getMessage());
        }
        self::assertFileExists($this->root.'/.git/config');

        // a file protected by its own name stays protected wherever its folder goes
        $tool->call(['from' => 'app', 'to' => 'api']);
        self::assertFileExists($this->root.'/api/.env');
    }

    public function testRefusesTheRootTheMissingSourceAndAMoveIntoItself(): void
    {
        $tool = $this->tool();
        mkdir($this->root.'/dir');

        foreach ([['.', 'x'], ['dir', '.'], ['nope', 'x'], ['dir', 'dir/inner']] as [$from, $to]) {
            try {
                $tool->call(['from' => $from, 'to' => $to, 'create_dirs' => true]);
                self::fail(\sprintf('Moving "%s" to "%s" must be refused.', $from, $to));
            } catch (ToolCallException) {
                self::assertDirectoryExists($this->root.'/dir');
            }
        }
    }

    public function testBothPathsAreRequiredAndTheToolIsNeverReadOnly(): void
    {
        $tool = $this->tool();

        self::assertFalse($tool->readOnly());

        $this->expectException(ToolCallException::class);
        $tool->call(['from' => 'a.txt']);
    }

    public function testABatchMovesEverythingAndKeepsNamesWithInto(): void
    {
        $tool = $this->tool();
        file_put_contents($this->root.'/a.pdf', 'a');
        file_put_contents($this->root.'/b.png', 'b');

        $result = json_decode($tool->call(['create_dirs' => true, 'moves' => [
            ['from' => 'a.pdf', 'into' => 'Docs/2024'],
            ['from' => 'b.png', 'to' => 'Images/photo.png'],
        ]]), true);

        self::assertSame(2, $result['moved']);
        self::assertSame(['Docs/2024', 'Docs', 'Images'], array_values(array_intersect(['Docs/2024', 'Docs', 'Images'], $result['created_dirs'])));
        self::assertSame(['Docs/2024' => 1, 'Images' => 1], $result['by_destination']);
        self::assertSame('a', file_get_contents($this->root.'/Docs/2024/a.pdf'));
        self::assertSame('b', file_get_contents($this->root.'/Images/photo.png'));
    }

    public function testOneInvalidMoveMovesNothing(): void
    {
        $tool = $this->tool();
        file_put_contents($this->root.'/a.txt', 'a');
        file_put_contents($this->root.'/taken.txt', 't');

        foreach ([
            ['from' => 'missing.txt', 'to' => 'x.txt'],
            ['from' => 'a.txt', 'to' => 'taken.txt'],
            ['from' => 'a.txt', 'to' => '.env'],
            ['from' => 'a.txt', 'to' => '../out.txt'],
            ['from' => 'a.txt', 'to' => 'no/dir/a.txt'],
        ] as $bad) {
            file_put_contents($this->root.'/ok.txt', 'ok');
            try {
                $tool->call(['moves' => [['from' => 'ok.txt', 'to' => 'fine.txt'], $bad]]);
                self::fail('The batch must be refused.');
            } catch (ToolCallException $e) {
                self::assertStringContainsString('Nothing was moved', $e->getMessage());
                self::assertFileExists($this->root.'/ok.txt');
                self::assertFileDoesNotExist($this->root.'/fine.txt');
            }
        }
    }

    public function testRefusesMalformedAndConflictingBatches(): void
    {
        $tool = $this->tool();
        mkdir($this->root.'/dir');
        file_put_contents($this->root.'/a', 'a');
        file_put_contents($this->root.'/b', 'b');
        file_put_contents($this->root.'/dir/c', 'c');

        $tooMany = array_fill(0, FsMove::MAX_MOVES + 1, ['from' => 'a', 'to' => 'x']);
        $cases = [
            'empty' => ['moves' => []],
            'too many' => ['moves' => $tooMany],
            'to and into' => ['moves' => [['from' => 'a', 'to' => 'x', 'into' => 'y']]],
            'neither' => ['moves' => [['from' => 'a']]],
            'with from' => ['from' => 'a', 'moves' => [['from' => 'b', 'to' => 'x']]],
            'with overwrite' => ['overwrite' => true, 'moves' => [['from' => 'b', 'to' => 'x']]],
            'same source' => ['moves' => [['from' => 'a', 'to' => 'x'], ['from' => 'a', 'to' => 'y']]],
            'same target' => ['moves' => [['from' => 'a', 'to' => 'x'], ['from' => 'b', 'to' => 'x']]],
            'swap' => ['moves' => [['from' => 'a', 'to' => 'b'], ['from' => 'b', 'to' => 'a']]],
            'chain' => ['moves' => [['from' => 'a', 'to' => 'b'], ['from' => 'b', 'to' => 'z']]],
            'ancestor' => ['moves' => [['from' => 'dir', 'to' => 'moved'], ['from' => 'a', 'to' => 'dir/a']]],
        ];

        foreach ($cases as $name => $arguments) {
            try {
                $tool->call($arguments);
                self::fail(\sprintf('"%s" must be refused.', $name));
            } catch (ToolCallException) {
                self::assertFileExists($this->root.'/a', $name);
                self::assertFileExists($this->root.'/b', $name);
                self::assertFileExists($this->root.'/dir/c', $name);
            }
        }
    }

    public function testASymlinkSourceIsRefusedAndItsTargetStays(): void
    {
        $tool = $this->tool();
        file_put_contents($this->root.'/real.txt', 'r');
        symlink($this->root.'/real.txt', $this->root.'/link.txt');

        try {
            $tool->call(['moves' => [['from' => 'link.txt', 'to' => 'moved.txt']]]);
            self::fail('A symlink must be refused.');
        } catch (ToolCallException $e) {
            self::assertStringContainsString('symlink', $e->getMessage());
        }

        self::assertFileExists($this->root.'/real.txt');
        self::assertTrue(is_link($this->root.'/link.txt'));
    }

    public function testAnErrorHalfwayPutsTheDoneMovesBackAndRemovesTheCreatedFolders(): void
    {
        $tool = $this->tool();
        file_put_contents($this->root.'/a.txt', 'a');
        file_put_contents($this->root.'/b.txt', 'b');

        if (0 === posix_geteuid()) {
            self::markTestSkipped('root ignores the permissions this test relies on.');
        }

        // a read-only parent makes the second rename fail after the first one went through
        mkdir($this->root.'/locked');
        file_put_contents($this->root.'/locked/c.txt', 'c');
        chmod($this->root.'/locked', 0555);

        try {
            $tool->call(['create_dirs' => true, 'moves' => [
                ['from' => 'a.txt', 'to' => 'new/a.txt'],
                ['from' => 'locked/c.txt', 'to' => 'new/c.txt'],
            ]]);
            self::fail('The second move must fail.');
        } catch (ToolCallException $e) {
            self::assertStringContainsString('put back', $e->getMessage());
        } finally {
            chmod($this->root.'/locked', 0755);
        }

        self::assertFileExists($this->root.'/a.txt');
        self::assertDirectoryDoesNotExist($this->root.'/new');
    }

    public function testASnapshotHoldsOneEmptyEntryPerMoveAndTheCreatedFolders(): void
    {
        $tool = $this->tool();
        file_put_contents($this->root.'/a', 'a');
        file_put_contents($this->root.'/b', 'b');

        $entries = $tool->snapshot(['create_dirs' => true, 'moves' => [['from' => 'a', 'into' => 'x/y'], ['from' => 'b', 'into' => 'x']]]);

        self::assertCount(2, $entries);
        self::assertSame(['x/y', 'x'], $entries[0]->createdDirs);
        self::assertSame(0, $entries[0]->bytes() + $entries[1]->bytes());
    }

    public function testACaseOnlyRenameIsAllowedWhenTheFilesystemFoldsCase(): void
    {
        $tool = $this->tool();
        file_put_contents($this->root.'/Case.txt', 'a');
        if (!file_exists($this->root.'/case.txt')) {
            self::markTestSkipped('A case-sensitive filesystem.');
        }

        $tool->call(['moves' => [['from' => 'Case.txt', 'to' => 'case.txt']]]);

        self::assertContains('case.txt', scandir($this->root));
    }

    private function tool(): FsMove
    {
        $this->createWorkspace();

        return new FsMove(new PathGuard(Workspace::open($this->root), new DenyList()));
    }
}

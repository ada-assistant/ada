<?php

declare(strict_types=1);

namespace Ada\Cli\Tests\Tool\Undo;

use Ada\Cli\Policy\DenyList;
use Ada\Cli\Policy\PathGuard;
use Ada\Cli\Policy\Workspace;
use Ada\Cli\Tests\Tool\WorkspaceFixtureTrait;
use Ada\Cli\Tool\FsDelete;
use Ada\Cli\Tool\FsEdit;
use Ada\Cli\Tool\FsMove;
use Ada\Cli\Tool\FsWrite;
use Ada\Cli\Tool\LocalToolInterface;
use Ada\Cli\Tool\Trash;
use Ada\Cli\Tool\Undo\TurnSnapshots;
use Ada\Cli\Tool\Undo\UndoableToolInterface;
use PHPUnit\Framework\TestCase;

final class TurnSnapshotsTest extends TestCase
{
    use WorkspaceFixtureTrait;

    private TurnSnapshots $snapshots;
    private PathGuard $guard;

    public function testANewFileIsRemoved(): void
    {
        $this->setUpWorkspace();
        $this->snapshots->beginGroup();

        $this->apply(new FsWrite($this->guard), ['path' => 'new.txt', 'content' => 'hello']);
        $report = $this->snapshots->undoLastGroup($this->guard);

        self::assertFileDoesNotExist($this->root.'/new.txt');
        self::assertSame(['new.txt'], $report->restored);
        self::assertSame([], $report->skipped);
    }

    public function testTheFoldersAWriteOrAMoveCreatedLeaveWithIt(): void
    {
        $this->setUpWorkspace();
        mkdir($this->root.'/kept');
        file_put_contents($this->root.'/a.txt', 'a');
        $this->snapshots->beginGroup();

        $this->apply(new FsWrite($this->guard), ['path' => 'kept/deep/er/new.txt', 'content' => 'hello', 'create_dirs' => true]);
        $this->apply(new FsMove($this->guard), ['from' => 'a.txt', 'to' => 'moved/to/a.txt', 'create_dirs' => true]);
        $this->snapshots->undoLastGroup($this->guard);

        self::assertDirectoryDoesNotExist($this->root.'/kept/deep');
        self::assertDirectoryDoesNotExist($this->root.'/moved');
        self::assertDirectoryExists($this->root.'/kept');
        self::assertSame('a', file_get_contents($this->root.'/a.txt'));
    }

    public function testAnOverwriteComesBackWithItsMode(): void
    {
        $this->setUpWorkspace();
        file_put_contents($this->root.'/run.sh', 'old');
        chmod($this->root.'/run.sh', 0755);
        $this->snapshots->beginGroup();

        $this->apply(new FsWrite($this->guard), ['path' => 'run.sh', 'content' => 'new']);
        $this->snapshots->undoLastGroup($this->guard);

        clearstatcache();
        self::assertSame('old', file_get_contents($this->root.'/run.sh'));
        self::assertSame(0755, fileperms($this->root.'/run.sh') & 0777);
    }

    public function testSeveralEditsOfOneFileAreUndoneNewestFirst(): void
    {
        $this->setUpWorkspace();
        file_put_contents($this->root.'/a.txt', 'one');
        $this->snapshots->beginGroup();

        $this->apply(new FsEdit($this->guard), ['path' => 'a.txt', 'old_string' => 'one', 'new_string' => 'two']);
        $this->apply(new FsEdit($this->guard), ['path' => 'a.txt', 'old_string' => 'two', 'new_string' => 'three']);
        $report = $this->snapshots->undoLastGroup($this->guard);

        self::assertSame('one', file_get_contents($this->root.'/a.txt'));
        self::assertSame(['a.txt'], $report->restored);
    }

    public function testAFileChangedSinceIsLeftAloneAndSaid(): void
    {
        $this->setUpWorkspace();
        file_put_contents($this->root.'/a.txt', 'old');
        $this->snapshots->beginGroup();
        $this->apply(new FsWrite($this->guard), ['path' => 'a.txt', 'content' => 'new']);
        file_put_contents($this->root.'/a.txt', 'edited by the user');

        $report = $this->snapshots->undoLastGroup($this->guard);

        self::assertSame('edited by the user', file_get_contents($this->root.'/a.txt'));
        self::assertSame([], $report->restored);
        self::assertSame([['a.txt', 'changed since']], $report->skipped);
    }

    public function testAMoveIsMovedBackAndWhatItOverwroteReturns(): void
    {
        $this->setUpWorkspace();
        file_put_contents($this->root.'/a.txt', 'a');
        file_put_contents($this->root.'/b.txt', 'b');
        $this->snapshots->beginGroup();

        $this->apply(new FsMove($this->guard), ['from' => 'a.txt', 'to' => 'b.txt', 'overwrite' => true]);
        self::assertFileDoesNotExist($this->root.'/a.txt');
        $report = $this->snapshots->undoLastGroup($this->guard);

        self::assertSame('a', file_get_contents($this->root.'/a.txt'));
        self::assertSame('b', file_get_contents($this->root.'/b.txt'));
        self::assertSame(['a.txt', 'b.txt'], $report->restored);
    }

    public function testABatchOfMovesComesBackWhole(): void
    {
        $this->setUpWorkspace();
        file_put_contents($this->root.'/a.txt', 'a');
        file_put_contents($this->root.'/b.txt', 'b');
        $this->snapshots->beginGroup();

        $this->apply(new FsMove($this->guard), ['create_dirs' => true, 'moves' => [
            ['from' => 'a.txt', 'into' => 'Docs/2024'],
            ['from' => 'b.txt', 'into' => 'Docs'],
        ]]);
        $report = $this->snapshots->undoLastGroup($this->guard);

        self::assertSame('a', file_get_contents($this->root.'/a.txt'));
        self::assertSame('b', file_get_contents($this->root.'/b.txt'));
        self::assertDirectoryDoesNotExist($this->root.'/Docs');
        self::assertSame([], $report->skipped);
    }

    public function testAFolderACreatedBatchMadeAndTheUserFilledIsLeftAlone(): void
    {
        $this->setUpWorkspace();
        file_put_contents($this->root.'/a.txt', 'a');
        $this->snapshots->beginGroup();

        $this->apply(new FsMove($this->guard), ['create_dirs' => true, 'moves' => [['from' => 'a.txt', 'into' => 'Docs']]]);
        file_put_contents($this->root.'/Docs/mine.txt', 'mine');
        $this->snapshots->undoLastGroup($this->guard);

        self::assertFileExists($this->root.'/a.txt');
        self::assertFileExists($this->root.'/Docs/mine.txt');
    }

    public function testAMoveIsNotUndoneOverSomethingThatTookItsPlace(): void
    {
        $this->setUpWorkspace();
        file_put_contents($this->root.'/a.txt', 'a');
        $this->snapshots->beginGroup();
        $this->apply(new FsMove($this->guard), ['from' => 'a.txt', 'to' => 'b.txt']);
        file_put_contents($this->root.'/a.txt', 'a new file');

        $report = $this->snapshots->undoLastGroup($this->guard);

        self::assertSame('a new file', file_get_contents($this->root.'/a.txt'));
        self::assertFileExists($this->root.'/b.txt');
        self::assertSame('a.txt', $report->skipped[0][0]);
    }

    public function testADeletedTreeComesBackWithItsEmptyFoldersAndLinks(): void
    {
        $this->setUpWorkspace();
        mkdir($this->root.'/dir/empty', 0777, true);
        mkdir($this->root.'/dir/sub');
        file_put_contents($this->root.'/dir/a.txt', 'a');
        file_put_contents($this->root.'/dir/sub/b.txt', 'b');
        symlink('a.txt', $this->root.'/dir/link');
        $this->snapshots->beginGroup();

        $this->apply(new FsDelete($this->guard), ['path' => 'dir', 'recursive' => true, 'permanent' => true]);
        self::assertDirectoryDoesNotExist($this->root.'/dir');
        $report = $this->snapshots->undoLastGroup($this->guard);

        self::assertSame('a', file_get_contents($this->root.'/dir/a.txt'));
        self::assertSame('b', file_get_contents($this->root.'/dir/sub/b.txt'));
        self::assertDirectoryExists($this->root.'/dir/empty');
        self::assertSame('a.txt', readlink($this->root.'/dir/link'));
        self::assertSame(['dir'], $report->restored);
    }

    public function testADeletedTreeIsNotRestoredOverExistingFiles(): void
    {
        $this->setUpWorkspace();
        mkdir($this->root.'/dir');
        file_put_contents($this->root.'/dir/a.txt', 'a');
        $this->snapshots->beginGroup();
        $this->apply(new FsDelete($this->guard), ['path' => 'dir', 'recursive' => true, 'permanent' => true]);
        mkdir($this->root.'/dir');
        file_put_contents($this->root.'/dir/a.txt', 'someone else');

        $report = $this->snapshots->undoLastGroup($this->guard);

        self::assertSame('someone else', file_get_contents($this->root.'/dir/a.txt'));
        self::assertStringContainsString('1 of 2 entries not restored', $report->skipped[0][1]);
    }

    public function testEachUndoGoesUpOneGroupAndEmptyGroupsAreSkipped(): void
    {
        $this->setUpWorkspace();
        $this->snapshots->beginGroup();
        $this->apply(new FsWrite($this->guard), ['path' => 'one.txt', 'content' => '1']);
        $this->snapshots->beginGroup();
        $this->apply(new FsWrite($this->guard), ['path' => 'two.txt', 'content' => '2']);
        $this->snapshots->beginGroup();
        $this->snapshots->beginGroup();

        self::assertSame(['two.txt'], $this->snapshots->lastGroupFiles());
        self::assertSame(['two.txt'], $this->snapshots->undoLastGroup($this->guard)->restored);
        self::assertSame(['one.txt'], $this->snapshots->lastGroupFiles());
        self::assertSame(['one.txt'], $this->snapshots->undoLastGroup($this->guard)->restored);

        self::assertSame([], $this->snapshots->lastGroupFiles());
        self::assertSame([], $this->snapshots->undoLastGroup($this->guard)->restored);
    }

    public function testNothingIsKeptWithoutAnOpenGroupOrAfterADiscard(): void
    {
        $this->setUpWorkspace();

        $this->apply(new FsWrite($this->guard), ['path' => 'a.txt', 'content' => 'a']);
        self::assertSame([], $this->snapshots->lastGroupFiles(), 'a process that never opens a group (-p) records nothing');

        $this->snapshots->beginGroup();
        $tool = new FsWrite($this->guard);
        $this->snapshots->stage($tool->snapshot(['path' => 'b.txt', 'content' => 'b']));
        $this->snapshots->discard();
        $this->snapshots->commit();

        self::assertSame([], $this->snapshots->lastGroupFiles());
    }

    public function testTheOldestGroupsAreDroppedPastTheByteCap(): void
    {
        $this->setUpWorkspace();
        $content = str_repeat('x', FsWrite::MAX_BYTES);
        $groups = 40;

        for ($i = 0; $i < $groups; ++$i) {
            $this->snapshots->beginGroup();
            $this->apply(new FsWrite($this->guard), ['path' => 'f'.$i.'.txt', 'content' => $content]);
        }

        $undone = 0;
        while ([] !== $this->snapshots->lastGroupFiles()) {
            self::assertSame(['f'.($groups - 1 - $undone).'.txt'], $this->snapshots->undoLastGroup($this->guard)->restored);
            ++$undone;
        }

        self::assertGreaterThan(25, $undone);
        self::assertLessThan($groups, $undone);
    }

    public function testAFileTooLargeToHaveBeenKeptIsSaidNotSilentlyDropped(): void
    {
        $this->setUpWorkspace();
        file_put_contents($this->root.'/big.txt', str_repeat('x', FsWrite::MAX_BYTES + 1));
        $this->snapshots->beginGroup();
        $this->apply(new FsWrite($this->guard), ['path' => 'big.txt', 'content' => 'small']);

        $report = $this->snapshots->undoLastGroup($this->guard);

        self::assertSame('small', file_get_contents($this->root.'/big.txt'));
        self::assertSame([['big.txt', 'too large to have been kept']], $report->skipped);
    }

    public function testAFileReplacedByASymlinkLeavingTheRootIsNeverWrittenThrough(): void
    {
        $this->setUpWorkspace();
        $outside = $this->root.'-outside.txt';
        file_put_contents($outside, 'outside');
        $this->snapshots->beginGroup();
        $this->apply(new FsWrite($this->guard), ['path' => 'a.txt', 'content' => 'new']);
        unlink($this->root.'/a.txt');
        symlink($outside, $this->root.'/a.txt');

        try {
            $report = $this->snapshots->undoLastGroup($this->guard);

            self::assertSame('outside', file_get_contents($outside));
            self::assertSame([], $report->restored);
            self::assertCount(1, $report->skipped);
        } finally {
            unlink($outside);
        }
    }

    public function testATrashedItemComesBackWithoutAnyContentKept(): void
    {
        $this->setUpWorkspace();
        $trash = $this->trash();
        $this->snapshots = new TurnSnapshots($trash);
        file_put_contents($this->root.'/big.bin', str_repeat('x', 3_000_000));
        mkdir($this->root.'/dir');
        file_put_contents($this->root.'/dir/a.txt', 'a');
        $this->snapshots->beginGroup();

        $this->apply(new FsDelete($this->guard, $trash), ['paths' => ['big.bin', 'dir'], 'recursive' => true]);
        self::assertFileDoesNotExist($this->root.'/big.bin');
        self::assertSame(['big.bin', 'dir'], $this->snapshots->lastGroupFiles());
        $report = $this->snapshots->undoLastGroup($this->guard);

        self::assertSame(3_000_000, filesize($this->root.'/big.bin'));
        self::assertSame('a', file_get_contents($this->root.'/dir/a.txt'));
        self::assertSame([], $report->skipped);
        self::assertEqualsCanonicalizing(['big.bin', 'dir'], $report->restored);
        self::assertSame([], array_values(array_diff(scandir($this->root.'-trash/info') ?: [], ['.', '..'])));
    }

    public function testATrashedItemIsNotRestoredOverSomethingNorWhenTheTrashWasEmptied(): void
    {
        $this->setUpWorkspace();
        $trash = $this->trash();
        $this->snapshots = new TurnSnapshots($trash);
        file_put_contents($this->root.'/a.txt', 'a');
        file_put_contents($this->root.'/b.txt', 'b');
        $this->snapshots->beginGroup();

        $this->apply(new FsDelete($this->guard, $trash), ['paths' => ['a.txt', 'b.txt']]);
        file_put_contents($this->root.'/a.txt', 'new');
        unlink($this->root.'-trash/files/b.txt');
        $report = $this->snapshots->undoLastGroup($this->guard);

        self::assertSame('new', file_get_contents($this->root.'/a.txt'));
        self::assertFileDoesNotExist($this->root.'/b.txt');
        self::assertSame([['b.txt', 'it is no longer in the Trash'], ['a.txt', 'something exists at the original path']], $report->skipped);
    }

    public function testAnEntryNeverReachesOutsideTheTrashFolder(): void
    {
        $this->setUpWorkspace();
        $this->snapshots = new TurnSnapshots($this->trash());
        file_put_contents($this->root.'/victim.txt', 'v');
        $this->snapshots->beginGroup();
        $this->snapshots->stage([new \Ada\Cli\Tool\Undo\UndoEntry(\Ada\Cli\Tool\Undo\UndoKind::Trash, 'x.txt', to: $this->root.'/victim.txt')]);
        $this->snapshots->commit();

        $report = $this->snapshots->undoLastGroup($this->guard);

        self::assertSame('the Trash is not available', $report->skipped[0][1] ?? null);
        self::assertFileExists($this->root.'/victim.txt');
    }

    private function trash(): Trash
    {
        return Trash::at($this->root.'-trash/files', $this->root.'-trash/info') ?? throw new \LogicException('no trash');
    }

    #[\PHPUnit\Framework\Attributes\After]
    protected function removeTrash(): void
    {
        if (isset($this->root)) {
            $this->removeRecursively($this->root.'-trash');
        }
    }

    private function setUpWorkspace(): void
    {
        $this->createWorkspace();
        $this->snapshots = new TurnSnapshots();
        $this->guard = new PathGuard(Workspace::open($this->root), new DenyList());
    }

    /**
     * What ToolCallHandler does around a call that goes through.
     *
     * @param array<string, mixed> $arguments
     */
    private function apply(LocalToolInterface&UndoableToolInterface $tool, array $arguments): void
    {
        $this->snapshots->stage($tool->snapshot($arguments));
        $tool->call($arguments);
        $this->snapshots->commit();
    }
}

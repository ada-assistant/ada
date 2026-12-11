<?php

declare(strict_types=1);

namespace Ada\Cli\Tests\Tool;

use Ada\Cli\Policy\DenyList;
use Ada\Cli\Policy\PathGuard;
use Ada\Cli\Policy\PathRefusedException;
use Ada\Cli\Policy\Workspace;
use Ada\Cli\Tool\FsWrite;
use Ada\Cli\Tool\ToolCallException;
use PHPUnit\Framework\TestCase;

final class FsWriteTest extends TestCase
{
    use WorkspaceFixtureTrait;

    public function testWritesANewFile(): void
    {
        $this->createWorkspace();
        $tool = new FsWrite(new PathGuard(Workspace::open($this->root), new DenyList()));

        $result = json_decode($tool->call(['path' => 'new.txt', 'content' => 'hello']), true);

        self::assertSame('hello', file_get_contents($this->root.'/new.txt'));
        self::assertSame(5, $result['bytes_written']);
        self::assertStringContainsString('+hello', $result['diff']);
    }

    public function testOverwriteProducesADiff(): void
    {
        $this->createWorkspace();
        file_put_contents($this->root.'/a.txt', "line1\nline2\n");

        $tool = new FsWrite(new PathGuard(Workspace::open($this->root), new DenyList()));
        $result = json_decode($tool->call(['path' => 'a.txt', 'content' => "line1\nchanged\n"]), true);

        self::assertStringContainsString('-line2', $result['diff']);
        self::assertStringContainsString('+changed', $result['diff']);
        self::assertStringNotContainsString('line1', $result['diff']); // common prefix stripped
    }

    public function testOverwriteKeepsTheFileMode(): void
    {
        $this->createWorkspace();
        file_put_contents($this->root.'/run.sh', "#!/bin/sh\n");
        chmod($this->root.'/run.sh', 0755);

        $tool = new FsWrite(new PathGuard(Workspace::open($this->root), new DenyList()));
        $tool->call(['path' => 'run.sh', 'content' => "#!/bin/sh\necho hi\n"]);

        clearstatcache();
        self::assertSame(0755, fileperms($this->root.'/run.sh') & 0777);
    }

    public function testTheTargetFileIsNeverLeftPartial(): void
    {
        $this->createWorkspace();
        file_put_contents($this->root.'/a.txt', 'original');

        $tool = new FsWrite(new PathGuard(Workspace::open($this->root), new DenyList()));
        $tool->call(['path' => 'a.txt', 'content' => 'replacement']);

        // the write goes through a temp file + rename(); nothing but the final content, or the
        // untouched original, should ever be observable on disk
        self::assertSame('replacement', file_get_contents($this->root.'/a.txt'));
        self::assertCount(0, glob($this->root.'/.a.txt.ada-tmp-*') ?: [], 'No leftover temp file.');
    }

    public function testRefusesMissingParentDirectoryWithoutCreateDirs(): void
    {
        $this->createWorkspace();
        $tool = new FsWrite(new PathGuard(Workspace::open($this->root), new DenyList()));

        $this->expectException(ToolCallException::class);
        $tool->call(['path' => 'sub/new.txt', 'content' => 'x']);
    }

    public function testCreatesParentDirectoriesWhenAsked(): void
    {
        $this->createWorkspace();
        $tool = new FsWrite(new PathGuard(Workspace::open($this->root), new DenyList()));

        $tool->call(['path' => 'sub/dir/new.txt', 'content' => 'x', 'create_dirs' => true]);

        self::assertSame('x', file_get_contents($this->root.'/sub/dir/new.txt'));
    }

    public function testRefusesAFileLargerThanTheCap(): void
    {
        $this->createWorkspace();
        $tool = new FsWrite(new PathGuard(Workspace::open($this->root), new DenyList()));

        $this->expectException(ToolCallException::class);
        $tool->call(['path' => 'big.txt', 'content' => str_repeat('x', 1_000_001)]);
    }

    public function testRefusesToWriteOutsideTheWorkspace(): void
    {
        $this->createWorkspace();
        $tool = new FsWrite(new PathGuard(Workspace::open($this->root), new DenyList()));

        $this->expectException(PathRefusedException::class);
        $tool->call(['path' => '../escape.txt', 'content' => 'x']);
    }

    public function testRefusesADeniedPath(): void
    {
        $this->createWorkspace();
        $tool = new FsWrite(new PathGuard(Workspace::open($this->root), new DenyList()));

        $this->expectException(PathRefusedException::class);
        $tool->call(['path' => '.env', 'content' => 'SECRET=1']);
    }
}

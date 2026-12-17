<?php

declare(strict_types=1);

namespace Ada\Cli\Tests\Tool;

use Ada\Cli\Policy\DenyList;
use Ada\Cli\Policy\PathGuard;
use Ada\Cli\Policy\Workspace;
use Ada\Cli\Tool\FsRead;
use Ada\Cli\Tool\ToolCallException;
use PHPUnit\Framework\TestCase;

final class FsReadTest extends TestCase
{
    use WorkspaceFixtureTrait;

    public function testRefusesAFileNotDownloadedYetInsteadOfWaitingForIt(): void
    {
        $this->createWorkspace();
        file_put_contents($this->root.'/cloud.txt', 'in the cloud');

        $tool = new FsRead(new PathGuard(Workspace::open($this->root), new DenyList()), static fn (): bool => true);

        $this->expectException(ToolCallException::class);
        $this->expectExceptionMessage('not downloaded');
        $tool->call(['path' => 'cloud.txt']);
    }

    public function testReadsAFileWithLineNumbers(): void
    {
        $this->createWorkspace();
        file_put_contents($this->root.'/a.txt', "one\ntwo\nthree");

        $tool = new FsRead(new PathGuard(Workspace::open($this->root), new DenyList()));
        $result = json_decode($tool->call(['path' => 'a.txt']), true);

        self::assertStringContainsString("1\tone", $result['content']);
        self::assertStringContainsString("3\tthree", $result['content']);
        self::assertSame(3, $result['total_lines']);
        self::assertFalse($result['truncated']);
    }

    public function testPaginatesWithOffsetAndLimit(): void
    {
        $this->createWorkspace();
        file_put_contents($this->root.'/a.txt', implode("\n", range(1, 10)));

        $tool = new FsRead(new PathGuard(Workspace::open($this->root), new DenyList()));
        $result = json_decode($tool->call(['path' => 'a.txt', 'offset' => 1, 'limit' => 3]), true);

        self::assertTrue($result['truncated']);
        self::assertSame(4, $result['next_offset']);
    }

    public function testRefusesABinaryFile(): void
    {
        $this->createWorkspace();
        file_put_contents($this->root.'/bin.dat', "\x00\x01\x02binary\xffdata");

        $tool = new FsRead(new PathGuard(Workspace::open($this->root), new DenyList()));

        $this->expectException(ToolCallException::class);
        $tool->call(['path' => 'bin.dat']);
    }

    public function testRequiresAPath(): void
    {
        $this->createWorkspace();
        $tool = new FsRead(new PathGuard(Workspace::open($this->root), new DenyList()));

        $this->expectException(ToolCallException::class);
        $tool->call([]);
    }
}

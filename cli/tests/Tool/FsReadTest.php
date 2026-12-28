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

    public function testAnEmptyFileIsReadAsEmpty(): void
    {
        $this->createWorkspace();
        touch($this->root.'/empty.txt');

        $result = json_decode((new FsRead(new PathGuard(Workspace::open($this->root), new DenyList())))->call(['path' => 'empty.txt']), true);

        self::assertSame(['path' => 'empty.txt', 'content' => '', 'total_lines' => 0, 'truncated' => false, 'next_offset' => null], $result);
    }

    public function testWindowsLineEndingsAndAMissingFinalNewlineAreRead(): void
    {
        $this->createWorkspace();
        file_put_contents($this->root.'/crlf.txt', "one\r\ntwo\r\nthree");

        $result = json_decode((new FsRead(new PathGuard(Workspace::open($this->root), new DenyList())))->call(['path' => 'crlf.txt']), true);

        self::assertSame("     1\tone\n     2\ttwo\n     3\tthree\n", $result['content']);
        self::assertSame(3, $result['total_lines']);
    }

    public function testAnEndlessLineIsCutAndTheNextOnesStillNumbered(): void
    {
        $this->createWorkspace();
        file_put_contents($this->root.'/min.js', str_repeat('x', 200_000)."\nsecond\n");

        $result = json_decode((new FsRead(new PathGuard(Workspace::open($this->root), new DenyList())))->call(['path' => 'min.js']), true);

        self::assertLessThan(3000, \strlen($result['content']));
        self::assertStringContainsString('line cut, 200000 bytes in all', $result['content']);
        self::assertStringContainsString("     2\tsecond\n", $result['content']);
        self::assertSame(2, $result['total_lines']);
    }

    public function testALongFileStopsAtTheCharacterBudgetAndSaysWhereToGoOn(): void
    {
        $this->createWorkspace();
        file_put_contents($this->root.'/big.txt', str_repeat(str_repeat('y', 99)."\n", 1000));

        $tool = new FsRead(new PathGuard(Workspace::open($this->root), new DenyList()));
        $first = json_decode($tool->call(['path' => 'big.txt', 'limit' => 2000]), true);
        $next = json_decode($tool->call(['path' => 'big.txt', 'offset' => $first['next_offset'], 'limit' => 1]), true);

        self::assertTrue($first['truncated']);
        self::assertSame(1000, $first['total_lines']);
        self::assertLessThanOrEqual(16_000, \strlen($first['content']));
        self::assertStringStartsWith(\sprintf('%6d', $first['next_offset']), $next['content']);
    }
}

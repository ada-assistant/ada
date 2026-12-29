<?php

declare(strict_types=1);

namespace Ada\Cli\Tests\Tool;

use Ada\Cli\Tool\AtomicFileWriter;
use Ada\Cli\Tool\ToolCallException;
use PHPUnit\Framework\TestCase;

final class AtomicFileWriterTest extends TestCase
{
    use WorkspaceFixtureTrait;

    public function testAFileWithSeveralNamesKeepsThemAll(): void
    {
        $this->createWorkspace();
        file_put_contents($this->root.'/a.txt', 'old');
        link($this->root.'/a.txt', $this->root.'/b.txt');

        AtomicFileWriter::write($this->root.'/a.txt', 'new', 'a.txt');

        self::assertSame('new', file_get_contents($this->root.'/b.txt'));
        self::assertSame([], glob($this->root.'/.a.txt.ada-tmp-*'));
    }

    public function testAnOrdinaryFileIsReplacedInOneStep(): void
    {
        $this->createWorkspace();
        file_put_contents($this->root.'/a.txt', 'old');
        $inode = fileinode($this->root.'/a.txt');

        AtomicFileWriter::write($this->root.'/a.txt', 'new', 'a.txt', 0600);

        clearstatcache();
        self::assertSame('new', file_get_contents($this->root.'/a.txt'));
        self::assertNotSame($inode, fileinode($this->root.'/a.txt'));
        self::assertSame(0600, fileperms($this->root.'/a.txt') & 0777);
    }

    public function testANewFileGetsTheUsualPermissionsAndAFailureLeavesNothingBehind(): void
    {
        $this->createWorkspace();
        $previous = umask(0o022);
        try {
            AtomicFileWriter::write($this->root.'/new.txt', 'x', 'new.txt');
        } finally {
            umask($previous);
        }

        clearstatcache();
        self::assertSame(0o644, fileperms($this->root.'/new.txt') & 0o777);

        try {
            AtomicFileWriter::write($this->root.'/missing/b.txt', 'x', 'missing/b.txt');
            self::fail('Expected a ToolCallException.');
        } catch (ToolCallException) {
            self::assertSame([], glob($this->root.'/.*ada-tmp*') ?: []);
        }
    }
}

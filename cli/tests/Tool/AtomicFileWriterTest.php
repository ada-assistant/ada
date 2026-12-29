<?php

declare(strict_types=1);

namespace Ada\Cli\Tests\Tool;

use Ada\Cli\Tool\AtomicFileWriter;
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
}

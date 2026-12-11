<?php

declare(strict_types=1);

namespace Ada\Cli\Tests\Support;

use Ada\Cli\Support\StateFile;
use PHPUnit\Framework\TestCase;

final class StateFileTest extends TestCase
{
    private string $directory;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir().'/ada-state-file-'.bin2hex(random_bytes(4));
    }

    protected function tearDown(): void
    {
        foreach (glob($this->directory.'/*/*') ?: [] as $file) {
            @unlink($file);
        }
        foreach (glob($this->directory.'/*') ?: [] as $file) {
            is_dir($file) ? @rmdir($file) : @unlink($file);
        }
        @rmdir($this->directory);
    }

    public function testWriteCreatesAPrivateFileInAPrivateDirectoryAndLeavesNoTemporary(): void
    {
        $path = $this->directory.'/nested/state.json';

        StateFile::write($path, 'one');
        StateFile::write($path, 'two');

        self::assertSame('two', file_get_contents($path));
        self::assertSame(0o600, fileperms($path) & 0o777);
        self::assertSame(0o700, fileperms($this->directory.'/nested') & 0o777);
        self::assertSame([], glob($this->directory.'/nested/*.tmp'));
    }

    public function testWriteReplacesAMorePermissiveFile(): void
    {
        mkdir($this->directory);
        $path = $this->directory.'/s';
        file_put_contents($path, 'x');
        chmod($path, 0o644);

        StateFile::write($path, 'y');

        self::assertSame(0o600, fileperms($path) & 0o777);
    }

    public function testLockedReturnsTheCallbackResultAndIsReleasedAfterwards(): void
    {
        $path = $this->directory.'/s';

        self::assertSame(42, StateFile::locked($path, static fn (): int => 42));
        self::assertSame('again', StateFile::locked($path, static fn (): string => 'again'));
    }

    public function testLockedReleasesTheLockWhenTheCallbackThrows(): void
    {
        $path = $this->directory.'/s';

        $this->expectException(\LogicException::class);
        try {
            StateFile::locked($path, static function (): void {
                throw new \LogicException('boom');
            });
        } finally {
            $other = fopen($path.'.lock', 'c');
            self::assertNotFalse($other);
            self::assertTrue(flock($other, \LOCK_EX | \LOCK_NB));
            fclose($other);
        }
    }
}

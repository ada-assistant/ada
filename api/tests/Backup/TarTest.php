<?php

declare(strict_types=1);

/*
 * This file is part of the Ada application.
 *
 * (c) Loïc Sapone <loic@sapone.fr>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace App\Tests\Backup;

use App\Backup\BackupException;
use App\Backup\TarReader;
use App\Backup\TarWriter;

final class TarTest extends BackupTestCase
{
    private function archive(callable $fill): string
    {
        $out = '';
        $writer = new TarWriter(self::sink($out));
        $fill($writer);
        $writer->finish();

        return $out;
    }

    /** @return list<array{string, string}> */
    private function read(string $archive): array
    {
        $reader = new TarReader(self::source($archive));
        $entries = [];
        while (null !== ($entry = $reader->next())) {
            $content = '';
            $reader->content(static function (string $chunk) use (&$content): void {
                $content .= $chunk;
            });
            $entries[] = [$entry->name, $content];
        }

        return $entries;
    }

    public function testWhatIsWrittenIsRead(): void
    {
        $big = random_bytes(70000);
        file_put_contents($this->tmp().'/big.bin', $big);

        $archive = $this->archive(function (TarWriter $w) use ($big): void {
            $w->addContent('manifest.json', '{"a":1}');
            $w->addFile('media/uploads/ab/file.bin', $this->tmp().'/big.bin', \strlen($big));
            $w->addContent('empty', '');
        });

        self::assertSame(0, \strlen($archive) % 512);
        self::assertSame([['manifest.json', '{"a":1}'], ['media/uploads/ab/file.bin', $big], ['empty', '']], $this->read($archive));
    }

    public function testALongNameIsSplitInTwoFieldsAndJoinedBack(): void
    {
        $name = 'media/'.str_repeat('d', 60).'/'.str_repeat('e', 60).'/file.png';

        $archive = $this->archive(static fn (TarWriter $w) => $w->addContent($name, 'x'));

        self::assertSame([[$name, 'x']], $this->read($archive));
    }

    public function testANameThatCannotBeSplitIsRefusedByTheWriter(): void
    {
        $this->expectException(BackupException::class);

        $this->archive(static fn (TarWriter $w) => $w->addContent(str_repeat('n', 120), 'x'));
    }

    public function testAFileThatChangedWhileItWasArchivedIsRefused(): void
    {
        file_put_contents($this->tmp().'/f', 'twelve bytes');

        $this->expectException(BackupException::class);
        $this->expectExceptionMessage('changed while');

        $this->archive(fn (TarWriter $w) => $w->addFile('f', $this->tmp().'/f', 5));
    }

    public function testTheWriterRefusesAnUnsafeName(): void
    {
        $this->expectException(BackupException::class);

        $this->archive(static fn (TarWriter $w) => $w->addContent('../escape', 'x'));
    }

    /** @return iterable<string, array{string}> */
    public static function unsafeNames(): iterable
    {
        yield 'parent directory' => ['../escape'];
        yield 'inside' => ['media/../../escape'];
        yield 'absolute' => ['/etc/passwd'];
        yield 'current directory' => ['media/./file'];
        yield 'empty segment' => ['media//file'];
        yield 'backslash' => ['media\\file'];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('unsafeNames')]
    public function testTheReaderRefusesAnEntryThatClimbsOut(string $name): void
    {
        $archive = $this->forged($name);

        $this->expectException(BackupException::class);

        $this->read($archive);
    }

    public function testTheReaderRefusesALink(): void
    {
        $this->expectException(BackupException::class);
        $this->expectExceptionMessage('neither a file nor a directory');

        $this->read($this->forged('link', '2'));
    }

    public function testTheReaderRefusesAnExtensionHeader(): void
    {
        $this->expectException(BackupException::class);

        $this->read($this->forged('pax', 'x'));
    }

    public function testACorruptedHeaderIsRefused(): void
    {
        $archive = $this->archive(static fn (TarWriter $w) => $w->addContent('a', 'x'));
        $archive[3] = 'Z';

        $this->expectException(BackupException::class);
        $this->expectExceptionMessage('corrupted');

        $this->read($archive);
    }

    public function testAnArchiveWithoutItsEndMarkerIsRefused(): void
    {
        $archive = $this->archive(static fn (TarWriter $w) => $w->addContent('a', 'x'));

        $this->expectException(BackupException::class);
        $this->expectExceptionMessage('incomplete');

        $this->read(substr($archive, 0, -1024));
    }

    public function testAnArchiveCutInsideAFileIsRefused(): void
    {
        $archive = $this->archive(static fn (TarWriter $w) => $w->addContent('a', str_repeat('x', 2000)));

        $this->expectException(BackupException::class);

        $this->read(substr($archive, 0, 700));
    }

    /** a header as a hostile archive would carry it: valid checksum, whatever name and type */
    private function forged(string $name, string $type = '0'): string
    {
        $header = str_pad($name, 100, "\0").'0000600'."\0".'0000000'."\0".'0000000'."\0".'00000000001'."\0".'00000000000'."\0".'        '.$type
            .str_repeat("\0", 100)."ustar\0".'00'.str_repeat("\0", 255);
        $header = str_pad($header, 512, "\0");
        $header = substr($header, 0, 148).\sprintf('%06o', array_sum(unpack('C*', $header)))."\0 ".substr($header, 156);

        return $header.str_pad('x', 512, "\0").str_repeat("\0", 1024);
    }
}

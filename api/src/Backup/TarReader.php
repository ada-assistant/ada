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

namespace App\Backup;

/**
 * Reads what TarWriter writes, and refuses everything else: an archive is not trusted. Only regular files and
 * directories; no link, no device, no extension header; every name goes through ArchivePath; the end marker is required,
 * so a truncated archive is an error and not a shorter archive.
 */
final class TarReader
{
    private int $remaining = 0;
    private int $padding = 0;
    private bool $ended = false;

    public function __construct(private readonly ByteSource $source)
    {
    }

    /** @throws BackupException */
    public function next(): ?TarEntry
    {
        if ($this->ended) {
            return null;
        }
        $this->skip($this->remaining + $this->padding);
        $this->remaining = $this->padding = 0;

        $block = ArchiveCipher::readAll($this->source, 512, true);
        if (512 !== \strlen($block)) {
            throw new BackupException('The archive ends abruptly: it is incomplete.');
        }

        if (1 !== preg_match('/[^\0]/', $block)) {
            $this->ended = true;

            return null;
        }

        if ('ustar' !== substr($block, 257, 5)) {
            throw new BackupException('The archive is not in the format Ada writes.');
        }

        $declared = substr($block, 148, 8);
        $sum = array_sum(unpack('C*', substr($block, 0, 148))) + array_sum(unpack('C*', substr($block, 156))) + 8 * 32;
        if (1 !== preg_match('/^[0-7]{1,6}[\0 ]*$/', $declared) || (int) octdec(trim($declared, "\0 ")) !== $sum) {
            throw new BackupException('A header of the archive is corrupted.');
        }

        $type = $block[156];
        if (!\in_array($type, ['0', "\0", '5'], true)) {
            throw new BackupException('The archive holds an entry that is neither a file nor a directory (a link, a device…): it is not trusted.');
        }

        $sizeField = rtrim(substr($block, 124, 12), "\0 ");
        if (1 !== preg_match('/^[0-7]{1,11}$/', $sizeField)) {
            throw new BackupException('A header of the archive carries a size that is not valid.');
        }
        $size = (int) octdec($sizeField);

        $name = rtrim(substr($block, 0, 100), "\0");
        $prefix = rtrim(substr($block, 345, 155), "\0");
        $path = ArchivePath::assertSafe('' === $prefix ? $name : $prefix.'/'.$name);

        $isDirectory = '5' === $type;
        $this->remaining = $isDirectory ? 0 : $size;
        $this->padding = $isDirectory ? 0 : (512 - $size % 512) % 512;

        return new TarEntry(rtrim($path, '/'), $isDirectory ? 0 : $size, $isDirectory);
    }

    /**
     * Hands the content of the current entry to $write, a chunk at a time.
     *
     * @param callable(string): void $write
     */
    public function content(callable $write): void
    {
        while ($this->remaining > 0) {
            $chunk = $this->source->read(min(65536, $this->remaining));
            if ('' === $chunk) {
                throw new BackupException('The archive ends abruptly: it is incomplete.');
            }
            $this->remaining -= \strlen($chunk);
            $write($chunk);
        }
    }

    public function close(): void
    {
        $this->source->close();
    }

    private function skip(int $bytes): void
    {
        while ($bytes > 0) {
            $chunk = $this->source->read(min(65536, $bytes));
            if ('' === $chunk) {
                throw new BackupException('The archive ends abruptly: it is incomplete.');
            }
            $bytes -= \strlen($chunk);
        }
    }
}

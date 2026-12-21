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
 * A ustar writer, only what an archive of ours holds: regular files, written as a stream. Not the `tar` of the host:
 * busybox and GNU differ, and the reader below must accept exactly what this writes and nothing else.
 */
final class TarWriter
{
    // the size field holds 11 octal digits
    public const int MAX_SIZE = 0o77777777777;

    public function __construct(private readonly ByteSink $sink)
    {
    }

    public function addContent(string $name, string $content): void
    {
        $this->sink->write($this->header($name, \strlen($content)));
        $this->sink->write($content.str_repeat("\0", self::padding(\strlen($content))));
    }

    /** @param int $size the size the manifest announced: a file that changed meanwhile is refused, not archived as a different one */
    public function addFile(string $name, string $path, int $size): void
    {
        $handle = @fopen($path, 'r');
        if (false === $handle) {
            throw new BackupException('A file to archive cannot be read.');
        }

        try {
            $this->sink->write($this->header($name, $size));
            $written = 0;
            while (!feof($handle)) {
                $chunk = fread($handle, 65536);
                if (false === $chunk || '' === $chunk) {
                    break;
                }
                $written += \strlen($chunk);
                if ($written > $size) {
                    throw new BackupException('A file changed while it was being archived.');
                }
                $this->sink->write($chunk);
            }
            if ($written !== $size) {
                throw new BackupException('A file changed while it was being archived.');
            }
            $this->sink->write(str_repeat("\0", self::padding($size)));
        } finally {
            fclose($handle);
        }
    }

    public function finish(): void
    {
        $this->sink->write(str_repeat("\0", 1024));
    }

    private static function padding(int $size): int
    {
        return (512 - $size % 512) % 512;
    }

    private function header(string $name, int $size): string
    {
        ArchivePath::assertSafe($name);
        if ($size < 0 || $size > self::MAX_SIZE) {
            throw new BackupException('A file is too large for the archive format (8 GiB at most).');
        }

        $prefix = '';
        if (\strlen($name) > 100) {
            $cut = strrpos(substr($name, 0, 156), '/');
            if (false === $cut || \strlen($name) - $cut - 1 > 100 || '' === substr($name, $cut + 1)) {
                throw new BackupException('A file name is too long for the archive format.');
            }
            $prefix = substr($name, 0, $cut);
            $name = substr($name, $cut + 1);
        }

        $header = str_pad($name, 100, "\0")
            .'0000600'."\0"        // mode
            .'0000000'."\0"        // uid
            .'0000000'."\0"        // gid
            .\sprintf('%011o', $size)."\0"
            .\sprintf('%011o', time())."\0"
            .'        '            // checksum, as spaces while it is computed
            .'0'                   // a regular file
            .str_repeat("\0", 100) // link name
            ."ustar\0".'00'
            .str_repeat("\0", 32)  // user name
            .str_repeat("\0", 32)  // group name
            .'0000000'."\0"        // device major
            .'0000000'."\0"        // device minor
            .str_pad($prefix, 155, "\0");

        $header = str_pad($header, 512, "\0");
        $checksum = array_sum(unpack('C*', $header));

        return substr($header, 0, 148).\sprintf('%06o', $checksum)."\0 ".substr($header, 156);
    }
}

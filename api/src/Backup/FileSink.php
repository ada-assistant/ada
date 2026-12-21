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

final class FileSink implements ByteSink
{
    /** @var resource|null */
    private $handle;

    public function __construct(private readonly string $path)
    {
        // never readable by anyone else, not even for the instant between the creation and a chmod
        $previous = umask(0o177);
        try {
            $handle = @fopen($path, 'x');
        } finally {
            umask($previous);
        }

        if (false === $handle) {
            throw new BackupException('The archive cannot be created in the backup directory.');
        }
        $this->handle = $handle;
    }

    public function write(string $bytes): void
    {
        // fwrite() returns fewer bytes than asked when the disk is full, without failing
        if (null === $this->handle || @fwrite($this->handle, $bytes) !== \strlen($bytes)) {
            throw new BackupException('The archive cannot be written: is the backup disk full?');
        }
    }

    public function close(): void
    {
        if (null !== $this->handle) {
            fclose($this->handle);
            $this->handle = null;
        }
    }
}

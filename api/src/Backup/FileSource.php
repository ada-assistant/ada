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

final class FileSource implements ByteSource
{
    /** @var resource|null */
    private $handle;

    public function __construct(string $path)
    {
        $handle = @fopen($path, 'r');
        if (false === $handle) {
            throw new BackupException('The archive cannot be read.');
        }
        $this->handle = $handle;
    }

    public function read(int $length): string
    {
        if (null === $this->handle) {
            return '';
        }

        $data = fread($this->handle, max(1, $length));

        return false === $data ? '' : $data;
    }

    public function close(): void
    {
        if (null !== $this->handle) {
            fclose($this->handle);
            $this->handle = null;
        }
    }
}

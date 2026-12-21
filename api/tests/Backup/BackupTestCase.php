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

use App\Backup\ByteSink;
use App\Backup\ByteSource;
use PHPUnit\Framework\TestCase;

/** in-memory ends for the archive classes, and a temporary directory that is always removed */
abstract class BackupTestCase extends TestCase
{
    private ?string $tmp = null;

    protected function tmp(): string
    {
        if (null === $this->tmp) {
            $this->tmp = sys_get_temp_dir().'/ada-backup-test-'.bin2hex(random_bytes(6));
            mkdir($this->tmp, 0o700);
        }

        return $this->tmp;
    }

    protected function tearDown(): void
    {
        if (null !== $this->tmp) {
            self::remove($this->tmp);
        }
    }

    protected static function remove(string $path): void
    {
        if (is_link($path) || is_file($path)) {
            unlink($path);

            return;
        }
        foreach (scandir($path) ?: [] as $entry) {
            if ('.' !== $entry && '..' !== $entry) {
                self::remove($path.'/'.$entry);
            }
        }
        rmdir($path);
    }

    protected static function sink(string &$into): ByteSink
    {
        return new class($into) implements ByteSink {
            public function __construct(private string &$into)
            {
            }

            public function write(string $bytes): void
            {
                $this->into .= $bytes;
            }

            public function close(): void
            {
            }
        };
    }

    protected static function source(string $bytes): ByteSource
    {
        return new class($bytes) implements ByteSource {
            private int $offset = 0;

            public function __construct(private readonly string $bytes)
            {
            }

            public function read(int $length): string
            {
                // short reads, like a pipe or a file: the readers must loop
                $chunk = substr($this->bytes, $this->offset, min($length, 7000));
                $this->offset += \strlen($chunk);

                return $chunk;
            }

            public function close(): void
            {
            }
        };
    }
}

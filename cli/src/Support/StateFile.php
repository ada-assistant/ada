<?php

declare(strict_types=1);

namespace Ada\Cli\Support;

/**
 * Small files several ada processes read and write at once: a write is never seen half done, and a
 * read-modify-write can be serialized on a lock file next to it.
 */
final class StateFile
{
    public static function write(string $path, string $contents): void
    {
        $directory = \dirname($path);
        if (!is_dir($directory) && !@mkdir($directory, 0o700, true) && !is_dir($directory)) {
            throw new \RuntimeException('Cannot create '.$directory);
        }

        $temporary = $path.'.'.bin2hex(random_bytes(4)).'.tmp';
        $previousUmask = umask(0o177);
        try {
            $written = file_put_contents($temporary, $contents);
        } finally {
            umask($previousUmask);
        }

        if (false === $written || !@chmod($temporary, 0o600) || !@rename($temporary, $path)) {
            @unlink($temporary);
            throw new \RuntimeException('Cannot write '.$path);
        }
    }

    /**
     * @template T
     *
     * @param \Closure(): T $callback
     *
     * @return T
     */
    public static function locked(string $path, \Closure $callback): mixed
    {
        $directory = \dirname($path);
        if (!is_dir($directory) && !@mkdir($directory, 0o700, true) && !is_dir($directory)) {
            throw new \RuntimeException('Cannot create '.$directory);
        }

        $previousUmask = umask(0o177);
        try {
            $handle = fopen($path.'.lock', 'c');
        } finally {
            umask($previousUmask);
        }

        if (false === $handle || !flock($handle, \LOCK_EX)) {
            throw new \RuntimeException('Cannot lock '.$path);
        }

        try {
            return $callback();
        } finally {
            flock($handle, \LOCK_UN);
            fclose($handle);
        }
    }
}

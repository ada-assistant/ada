<?php

declare(strict_types=1);

namespace Ada\Cli\Tool;

/**
 * Writes through a temp file + `rename()`, so a crash or a killed process never leaves the target
 * half-written. A file with several names is written in place instead: a rename would give this name
 * a new inode and leave the other ones on the old content.
 */
final class AtomicFileWriter
{
    /**
     * @param ?int $mode permissions to give the new file, e.g. those of the file it replaces
     *
     * @throws ToolCallException
     */
    public static function write(string $resolved, string $content, string $displayPath, ?int $mode = null): void
    {
        $stat = is_file($resolved) && !is_link($resolved) ? @stat($resolved) : false;
        if (false !== $stat && $stat['nlink'] > 1) {
            if (false === @file_put_contents($resolved, $content, \LOCK_EX)) {
                throw ToolCallException::because(\sprintf('Could not write "%s".', $displayPath));
            }

            if (null !== $mode) {
                @chmod($resolved, $mode);
            }

            return;
        }

        $temporary = \dirname($resolved).'/.'.basename($resolved).'.ada-tmp-'.bin2hex(random_bytes(4));
        // created for the user alone: the new content of a private file is not readable by others until its mode is set
        if (!@touch($temporary) || !@chmod($temporary, 0o600) || false === @file_put_contents($temporary, $content)) {
            @unlink($temporary);

            throw ToolCallException::because(\sprintf('Could not write "%s".', $displayPath));
        }

        // a new file gets what the user's umask gives any file
        chmod($temporary, $mode ?? 0o666 & ~umask());

        if (!rename($temporary, $resolved)) {
            @unlink($temporary);

            throw ToolCallException::because(\sprintf('Could not finalize the write to "%s".', $displayPath));
        }
    }
}

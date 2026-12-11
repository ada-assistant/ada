<?php

declare(strict_types=1);

namespace Ada\Cli\Tool;

/**
 * Writes through a temp file + `rename()`, so a crash or a killed process never leaves the target
 * half-written.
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
        $temporary = \dirname($resolved).'/.'.basename($resolved).'.ada-tmp-'.bin2hex(random_bytes(4));
        if (false === file_put_contents($temporary, $content)) {
            throw ToolCallException::because(\sprintf('Could not write "%s".', $displayPath));
        }

        if (null !== $mode) {
            chmod($temporary, $mode);
        }

        if (!rename($temporary, $resolved)) {
            @unlink($temporary);

            throw ToolCallException::because(\sprintf('Could not finalize the write to "%s".', $displayPath));
        }
    }
}

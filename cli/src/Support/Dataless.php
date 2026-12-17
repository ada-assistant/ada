<?php

declare(strict_types=1);

namespace Ada\Cli\Support;

/**
 * A cloud file (iCloud Drive, a File Provider) that is listed but not downloaded: it has a size and no
 * block on disk, and opening it blocks until the whole file came over the network, with no timeout.
 * PHP cannot read the `SF_DATALESS` flag, so the missing blocks are the signal; it only holds on macOS,
 * where every non-empty file with no block seen on a real disk was one.
 */
final class Dataless
{
    public static function isPlaceholder(string $path): bool
    {
        if ('Darwin' !== \PHP_OS_FAMILY) {
            return false;
        }

        $stat = @lstat($path);

        return false !== $stat && self::hasNoLocalContent($stat['size'], $stat['blocks']);
    }

    public static function hasNoLocalContent(int $size, int $blocks): bool
    {
        return $size > 0 && 0 === $blocks;
    }
}

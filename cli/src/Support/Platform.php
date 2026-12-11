<?php

declare(strict_types=1);

namespace Ada\Cli\Support;

/**
 * The `<os>-<arch>` string reported to the server (`POST /api/cli/device/code`'s `platform`,
 * `POST /api/cli/session`'s `platform`) — extracted from Command\LoginCommand's own inline helper
 * so both call sites agree on the exact same format.
 */
final class Platform
{
    public static function detect(): string
    {
        $arch = strtolower(php_uname('m'));
        $os = 'Darwin' === \PHP_OS_FAMILY ? 'darwin' : 'linux';

        return \sprintf('%s-%s', $os, $arch);
    }
}

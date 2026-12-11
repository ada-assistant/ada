<?php

declare(strict_types=1);

namespace Ada\Cli\Update;

/**
 * How this `ada` is running: from a checkout, as `php ada.phar`, or as the static binary.
 */
enum Runtime: string
{
    case Source = 'source';
    case Phar = 'phar';
    case StaticBinary = 'static binary';

    public static function detect(): self
    {
        if ('' === \Phar::running(false)) {
            return self::Source;
        }

        // the static binary is built with micro faking the cli SAPI, so only its PHP_BINARY (empty
        // or the binary itself, never a `php`) tells it from `php ada.phar`
        return str_starts_with(basename(\PHP_BINARY), 'php') ? self::Phar : self::StaticBinary;
    }
}

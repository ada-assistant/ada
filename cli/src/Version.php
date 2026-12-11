<?php

declare(strict_types=1);

namespace Ada\Cli;

final class Version
{
    // replaced in CI by the tag name (1.2.3) before `box compile`
    public const string TAG = '0.0.0-dev';

    // a development build is never refused nor told to upgrade: it is older than any release by construction
    public static function isDev(string $version = self::TAG): bool
    {
        return str_ends_with($version, '-dev');
    }

    // $version is older than $minimum; a development build never is
    public static function isOlderThan(?string $minimum, string $version = self::TAG): bool
    {
        return null !== $minimum && '' !== $minimum && !self::isDev($version) && version_compare($version, $minimum, '<');
    }
}

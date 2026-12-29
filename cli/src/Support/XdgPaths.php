<?php

declare(strict_types=1);

namespace Ada\Cli\Support;

/**
 * XDG base directories, mirroring Auth\CredentialStore's own inline resolution (kept private
 * there since it predates this helper).
 */
final class XdgPaths
{
    public static function configDir(string $app = 'ada'): string
    {
        $base = self::env('XDG_CONFIG_HOME') ?? self::env('HOME').'/.config';

        return $base.'/'.$app;
    }

    public static function cacheDir(string $app = 'ada'): string
    {
        $base = self::env('XDG_CACHE_HOME') ?? self::env('HOME').'/.cache';

        return $base.'/'.$app;
    }

    public static function stateDir(string $app = 'ada'): string
    {
        $base = self::env('XDG_STATE_HOME') ?? self::env('HOME').'/.local/state';

        return $base.'/'.$app;
    }

    private static function env(string $name): ?string
    {
        $value = getenv($name);

        return \is_string($value) && '' !== $value ? $value : null;
    }
}

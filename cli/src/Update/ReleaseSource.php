<?php

declare(strict_types=1);

namespace Ada\Cli\Update;

/**
 * Where releases come from: one fixed host and repository, never the Ada server's URL — a compromised
 * server must not be able to push a binary.
 */
final class ReleaseSource
{
    public const string REPOSITORY = 'ada-assistant/ada';
    public const string LATEST_URL = 'https://api.github.com/repos/'.self::REPOSITORY.'/releases/latest';

    public static function downloadBase(string $version): string
    {
        return 'https://github.com/'.self::REPOSITORY.'/releases/download/'.$version;
    }

    // only x.y.z is ever put into a URL or compared
    public static function normalizeTag(string $tag): ?string
    {
        return 1 === preg_match('/^(\d+\.\d+\.\d+)$/', $tag, $m) ? $m[1] : null;
    }
}

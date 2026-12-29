<?php

declare(strict_types=1);

namespace Ada\Cli\Sandbox;

use Ada\Cli\Policy\DenyList;
use Ada\Cli\Support\Git;

/**
 * The user's own ignore file (`core.excludesfile`), which git opens on every status: outside the
 * few git paths the sandbox already shows of the home directory, each command ends on a warning.
 * The path comes from the user's configuration, which a command cannot write, and is still only
 * accepted as a small regular file of the home directory that the deny list does not name.
 */
final class GitIgnoreFile
{
    private const int MAX_BYTES = 262_144;

    /**
     * @param (\Closure(list<string>): ?string)|null $run
     */
    public static function locate(string $home, DenyList $denyList, ?\Closure $run = null): ?string
    {
        $run ??= Git::runner($home, 2.0);
        $configured = trim((string) $run(['git', 'config', '--global', '--path', '--get', 'core.excludesfile']));
        if ('' === $configured || !str_starts_with($configured, '/')) {
            return null;
        }

        $real = realpath($configured);
        if (false === $real || !is_file($real) || !str_starts_with($real, rtrim($home, '/').'/') || filesize($real) > self::MAX_BYTES) {
            return null;
        }

        // the path is written into a sandbox profile as a quoted string
        if (1 !== preg_match('#^[\w./ @+~-]+$#u', $real)) {
            return null;
        }

        return $denyList->matches($real, $home) || $denyList->matchesAsRoot(\dirname($real)) ? null : $real;
    }
}

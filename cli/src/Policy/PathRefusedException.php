<?php

declare(strict_types=1);

namespace Ada\Cli\Policy;

/**
 * Thrown by PathGuard for a path outside the workspace root or matching the deny-list. The
 * message deliberately says nothing about which of the two, nor whether the path exists — it does not reveal whether the file exists.
 */
final class PathRefusedException extends PolicyException
{
    public static function forPath(): self
    {
        return new self('Refused by local policy: this path is outside the workspace root, or it is a protected file (a secret, a credential, git internals). Do not try another way to reach it: tell the user if you need it.');
    }
}

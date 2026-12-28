<?php

declare(strict_types=1);

namespace Ada\Cli\Sandbox;

use Ada\Cli\Policy\DenyList;

/**
 * `--no-sandbox`: the command runs with the user's full privileges, only the approval stands in
 * the way.
 */
final class NoSandbox implements Sandbox
{
    public function name(): string
    {
        return 'none';
    }

    public function wrap(string $command, string $root, string $tmp, bool $network, DenyList $denyList, ?string $cache = null): array
    {
        return ['/bin/sh', '-c', $command];
    }
}

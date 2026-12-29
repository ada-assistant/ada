<?php

declare(strict_types=1);

namespace Ada\Cli\Tests\Tool;

use Ada\Cli\Policy\DenyList;
use Ada\Cli\Sandbox\Sandbox;

final class RecordingSandbox implements Sandbox
{
    /** @var list<array{command: string, root: string, tmp: string, network: bool, cache?: string}> */
    public array $calls = [];

    public function name(): string
    {
        return 'recording';
    }

    public function wrap(string $command, string $root, string $tmp, bool $network, DenyList $denyList, ?string $cache = null): array
    {
        $this->calls[] = ['command' => $command, 'root' => $root, 'tmp' => $tmp, 'network' => $network] + (null === $cache ? [] : ['cache' => $cache]);

        return ['/bin/sh', '-c', $command];
    }
}

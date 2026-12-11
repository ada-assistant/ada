<?php

declare(strict_types=1);

namespace Ada\Cli\Tests\Tool\Walk;

use Ada\Cli\Policy\DenyList;
use Ada\Cli\Policy\PathGuard;
use Ada\Cli\Policy\Workspace;
use Ada\Cli\Tool\Walk\WalkOptions;
use Ada\Cli\Tool\Walk\WorkspaceWalker;
use PHPUnit\Framework\TestCase;

final class WorkspaceWalkerLimitTest extends TestCase
{
    public function testAWalkOverAProjectIsNeverLimited(): void
    {
        $root = sys_get_temp_dir().'/ada-walk-'.bin2hex(random_bytes(4));
        mkdir($root);
        file_put_contents($root.'/a.txt', '');

        try {
            $walker = new WorkspaceWalker(new PathGuard(Workspace::open($root), new DenyList()));
            $seen = [];
            $walker->walk($root, new WalkOptions(), static function (string $absolute) use (&$seen): bool {
                $seen[] = $absolute;

                return true;
            });

            self::assertCount(1, $seen);
            self::assertFalse($walker->limitReached());
        } finally {
            unlink($root.'/a.txt');
            rmdir($root);
        }
    }

    public function testAWalkOverTheWholeFilesystemStopsAtItsScanLimitAndSaysSo(): void
    {
        $root = sys_get_temp_dir().'/ada-walk-'.bin2hex(random_bytes(4));
        mkdir($root);
        for ($i = 0; $i < 10; ++$i) {
            touch($root.'/f'.$i);
        }

        try {
            $walker = new WorkspaceWalker(new PathGuard(Workspace::openReadOnly('/', new DenyList()), new DenyList()), 4);
            $visited = 0;
            $walker->walk($root, new WalkOptions(includeHidden: true, includeIgnored: true), static function () use (&$visited): bool {
                ++$visited;

                return true;
            });

            self::assertTrue($walker->limitReached());
            self::assertSame(4, $visited);
        } finally {
            array_map('unlink', glob($root.'/f*') ?: []);
            rmdir($root);
        }
    }
}

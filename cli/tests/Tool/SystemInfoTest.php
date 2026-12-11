<?php

declare(strict_types=1);

namespace Ada\Cli\Tests\Tool;

use Ada\Cli\Policy\Workspace;
use Ada\Cli\Tool\SystemInfo;
use PHPUnit\Framework\TestCase;

final class SystemInfoTest extends TestCase
{
    use WorkspaceFixtureTrait;

    public function testReportsBasicInfoWithoutLeakingTheEnvironment(): void
    {
        $this->createWorkspace();
        $tool = new SystemInfo(Workspace::open($this->root));

        $result = json_decode($tool->call([]), true);

        self::assertSame(\PHP_OS_FAMILY, $result['os']);
        self::assertSame(Workspace::open($this->root)->root, $result['workspace_root']);
        self::assertArrayNotHasKey('env', $result);
        self::assertArrayNotHasKey('user', $result);
    }
}

<?php

declare(strict_types=1);

namespace Ada\Cli\Tests\Mcp;

use Ada\Cli\Mcp\ToolRegistry;
use PHPUnit\Framework\TestCase;

final class ToolRegistryTest extends TestCase
{
    public function testFindsARegisteredTool(): void
    {
        $tool = new FakeTool('fs_read', readOnly: true);
        $registry = new ToolRegistry([$tool]);

        self::assertSame($tool, $registry->find('fs_read'));
        self::assertNull($registry->find('unknown'));
    }

    public function testResolvesTheLocalNameOfAServerQualifiedDeviceTool(): void
    {
        $registry = new ToolRegistry([new FakeTool('fs_write', readOnly: false), new FakeTool('write', readOnly: false)]);

        self::assertSame('fs_write', $registry->localName('device_my_laptop_fs_write'));
        self::assertSame('fs_write', $registry->localName('fs_write'));
        self::assertSame('device_laptop_unknown', $registry->localName('device_laptop_unknown'));
        self::assertSame('weather_forecast', $registry->localName('weather_forecast'));
    }

    public function testReadOnlyModeExcludesWriteTools(): void
    {
        $registry = new ToolRegistry([
            new FakeTool('fs_read', readOnly: true),
            new FakeTool('fs_write', readOnly: false),
        ], readOnlyMode: true);

        self::assertNotNull($registry->find('fs_read'));
        self::assertNull($registry->find('fs_write'));
        self::assertCount(1, $registry->all());
    }

    public function testAnnouncementShapeMatchesTheSessionAnnounceContract(): void
    {
        $registry = new ToolRegistry([new FakeTool('fs_read', readOnly: true)]);

        self::assertSame([
            [
                'name' => 'fs_read',
                'title' => 'Fake',
                'description' => 'A fake tool.',
                'inputSchema' => ['type' => 'object'],
                'annotations' => ['readOnlyHint' => true],
            ],
        ], $registry->toAnnouncement());
    }
}

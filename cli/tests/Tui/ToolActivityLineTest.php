<?php

declare(strict_types=1);

namespace Ada\Cli\Tests\Tui;

use Ada\Cli\Tui\Transcript\ToolActivityLine;
use Ada\Cli\Tui\Transcript\ToolState;
use PHPUnit\Framework\TestCase;

final class ToolActivityLineTest extends TestCase
{
    public function testARunningCallShowsItsTargetAndNoResult(): void
    {
        $line = self::plain(ToolActivityLine::format(ToolState::Running, 'fs_read', 'src/Foo.php', null, null));

        self::assertSame('⏺ fs_read(src/Foo.php)', $line);
    }

    public function testAFinishedCallShowsItsSummaryAndDuration(): void
    {
        $line = self::plain(ToolActivityLine::format(ToolState::Done, 'fs_read', 'src/Foo.php', '42 lines', 12.4));

        self::assertSame("⏺ fs_read(src/Foo.php)\n  └ 42 lines · 12 ms", $line);
    }

    public function testASlowCallShowsSeconds(): void
    {
        self::assertSame('1.2 s', ToolActivityLine::duration(1234.0));
        self::assertSame('999 ms', ToolActivityLine::duration(999.0));
        self::assertSame('0 ms', ToolActivityLine::duration(-1.0));
    }

    public function testAToolWithoutATargetOrResultIsACheckmark(): void
    {
        self::assertSame('✓ Web search', self::plain(ToolActivityLine::format(ToolState::Done, 'Web search', null, null, null)));
        self::assertSame('⏺ Web search', self::plain(ToolActivityLine::format(ToolState::Running, 'Web search', null, null, null)));
    }

    public function testTheDotColorFollowsTheState(): void
    {
        self::assertStringContainsString("\x1b[33m", ToolActivityLine::format(ToolState::Running, 't', null, null, null));
        self::assertStringContainsString("\x1b[32m", ToolActivityLine::format(ToolState::Done, 't', null, 'ok', 1.0));
        self::assertStringContainsString("\x1b[31m", ToolActivityLine::format(ToolState::Error, 't', null, 'error: x', 1.0));
    }

    public function testALongOrMultilineTargetIsReducedToOneLine(): void
    {
        $multi = self::plain(ToolActivityLine::format(ToolState::Running, 'shell_run', "echo a\necho b", null, null));
        $long = self::plain(ToolActivityLine::format(ToolState::Running, 'shell_run', str_repeat('x', 300), null, null));

        self::assertSame('⏺ shell_run(echo a …)', $multi);
        self::assertSame(1, substr_count($long, '…'));
        self::assertLessThan(150, mb_strlen($long));
    }

    public function testControlBytesFromTheServerNeverReachTheTerminal(): void
    {
        $line = ToolActivityLine::format(ToolState::Done, "evil\x1b]52;c;x\x07", "pa\x1bth", "ok\x07", 1.0);

        self::assertStringNotContainsString("\x07", $line);
        self::assertStringNotContainsString("\x1b]", $line);
        self::assertStringNotContainsString("pa\x1bth", $line);
    }

    private static function plain(string $ansi): string
    {
        return preg_replace('/\x1b\[[0-9;]*m/', '', $ansi) ?? $ansi;
    }
}

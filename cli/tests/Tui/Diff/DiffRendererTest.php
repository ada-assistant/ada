<?php

declare(strict_types=1);

namespace Ada\Cli\Tests\Tui\Diff;

use Ada\Cli\Support\UnifiedDiff;
use Ada\Cli\Tui\Diff\DiffRenderer;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Tui\Ansi\AnsiUtils;

final class DiffRendererTest extends TestCase
{
    public function testWithoutColourTheDiffIsLeftAsItIs(): void
    {
        self::assertSame("-old\n+new", DiffRenderer::render("-old\n+new", 3, false));
    }

    public function testRemovedAndAddedLinesAreColouredAndNumbered(): void
    {
        $rendered = DiffRenderer::render("-old\n-older\n+new", 9, true);
        $lines = explode("\n", $rendered);

        self::assertSame([' 9 -old', '10 -older', ' 9 +new'], array_map(AnsiUtils::stripAnsiCodes(...), $lines));
        self::assertStringContainsString("\x1b[31m-old", $lines[0]);
        self::assertStringContainsString("\x1b[32m+new", $lines[2]);
    }

    public function testColourNeitherAddsNorRemovesALine(): void
    {
        $diff = UnifiedDiff::compute("a\nb\nc\n", "a\nB\nB2\nc\n");

        self::assertSame(substr_count($diff, "\n"), substr_count(DiffRenderer::render($diff, 2, true), "\n"));
    }

    public function testTheTruncationMarkerIsNotNumbered(): void
    {
        $rendered = DiffRenderer::render("-old\n".UnifiedDiff::TRUNCATED, 1, true);

        self::assertSame(UnifiedDiff::TRUNCATED, AnsiUtils::stripAnsiCodes(explode("\n", $rendered)[1]));
    }

    public function testAnEscapeSequenceInTheContentNeverReachesTheTerminal(): void
    {
        $hostile = "-keep\x1b[2K\x1b[1A\n+evil\x07\x1b]52;c;AAAA\x07";

        foreach ([true, false] as $color) {
            $rendered = DiffRenderer::render($hostile, 1, $color);

            self::assertStringNotContainsString("\x1b[2K", $rendered);
            self::assertStringNotContainsString("\x1b]", $rendered);
            self::assertStringNotContainsString("\x07", $rendered);
            self::assertStringContainsString('-keep[2K[1A', AnsiUtils::stripAnsiCodes($rendered));
        }
    }

    public function testTheFirstChangedLineCountsTheUntouchedLinesAbove(): void
    {
        self::assertSame(3, UnifiedDiff::firstChangedLine("a\nb\nc\nd", "a\nb\nC\nd"));
        self::assertSame(1, UnifiedDiff::firstChangedLine('', "new\n"));
    }
}

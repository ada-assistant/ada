<?php

declare(strict_types=1);

namespace Ada\Cli\Tests\Support;

use Ada\Cli\Support\UnifiedDiff;
use PHPUnit\Framework\TestCase;

final class UnifiedDiffTest extends TestCase
{
    public function testIdenticalContentProducesAnEmptyDiff(): void
    {
        self::assertSame('', UnifiedDiff::compute("same\ncontent\n", "same\ncontent\n"));
    }

    public function testAppendedLinesShowOnlyAsAdditions(): void
    {
        $diff = UnifiedDiff::compute("a\nb\n", "a\nb\nc\n");

        self::assertSame('+c', $diff);
    }

    public function testRemovedLinesShowOnlyAsDeletions(): void
    {
        $diff = UnifiedDiff::compute("a\nb\nc\n", "a\nb\n");

        self::assertSame('-c', $diff);
    }

    public function testAChangedMiddleLineShowsAsRemovedThenAdded(): void
    {
        $diff = UnifiedDiff::compute("a\nold\nc\n", "a\nnew\nc\n");

        self::assertSame("-old\n+new", $diff);
    }

    public function testEmptyBeforeAndAfterAreIdentical(): void
    {
        self::assertSame('', UnifiedDiff::compute('', ''));
    }

    public function testALongDiffIsTruncatedAtTheGivenCap(): void
    {
        $diff = UnifiedDiff::compute('', str_repeat("x\n", 1000), maxChars: 100);

        self::assertLessThanOrEqual(100 + \strlen("\n… (diff truncated)"), \strlen($diff));
        self::assertStringEndsWith('… (diff truncated)', $diff);
    }

    public function testADiffUnderTheCapIsNotTruncated(): void
    {
        $diff = UnifiedDiff::compute('', "short\n", maxChars: 4000);

        self::assertStringNotContainsString('truncated', $diff);
    }
}

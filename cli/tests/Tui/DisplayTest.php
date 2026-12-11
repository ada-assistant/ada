<?php

declare(strict_types=1);

namespace Ada\Cli\Tests\Tui;

use Ada\Cli\Tui\Display;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class DisplayTest extends TestCase
{
    private const float NOW = 1_800_000_000.0;

    #[DataProvider('ages')]
    public function testAgo(int $secondsAgo, string $expected): void
    {
        self::assertSame($expected, Display::ago(gmdate(\DATE_ATOM, (int) self::NOW - $secondsAgo), self::NOW));
    }

    /**
     * @return iterable<string, array{int, string}>
     */
    public static function ages(): iterable
    {
        yield 'seconds' => [5, 'just now'];
        yield 'a future date' => [-30, 'just now'];
        yield 'minutes' => [300, '5 min ago'];
        yield 'hours' => [3 * 3600 + 10, '3 h ago'];
        yield 'days' => [2 * 86400, '2 d ago'];
        yield 'long ago' => [90 * 86400, gmdate('Y-m-d', (int) self::NOW - 90 * 86400)];
    }

    #[DataProvider('counts')]
    public function testTokens(int $count, string $expected): void
    {
        self::assertSame($expected, Display::tokens($count));
    }

    /**
     * @return iterable<string, array{int, string}>
     */
    public static function counts(): iterable
    {
        yield 'zero' => [0, '0'];
        yield 'under a thousand' => [850, '850'];
        yield 'a round thousand' => [2_000, '2k'];
        yield 'one decimal under ten thousand' => [1_540, '1.5k'];
        yield 'none above' => [14_200, '14k'];
        yield 'a window' => [32_768, '33k'];
        yield 'just under a million' => [999_400, '999k'];
        yield 'a million' => [1_000_000, '1M'];
        yield 'a quota' => [1_250_000, '1.3M'];
        yield 'negative is clamped' => [-5, '0'];
    }

    public function testAgoIsNullWhenUnknownOrUnreadable(): void
    {
        self::assertNull(Display::ago(null, self::NOW));
        self::assertNull(Display::ago('not a date', self::NOW));
    }

    public function testHostIsTheServersHostnameOrTheWholeStringWhenThereIsNone(): void
    {
        self::assertSame('ada.example.org', Display::host('https://ada.example.org:8443/path'));
        self::assertSame('weird server', Display::host('weird server'));
    }
}

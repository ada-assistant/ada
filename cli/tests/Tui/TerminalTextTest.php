<?php

declare(strict_types=1);

namespace Ada\Cli\Tests\Tui;

use Ada\Cli\Tui\TerminalText;
use PHPUnit\Framework\TestCase;

final class TerminalTextTest extends TestCase
{
    public function testStripsEscapeAndBell(): void
    {
        self::assertSame('fs_readREADME.md', TerminalText::sanitize("fs_read\x1bREADME.md\x07"));
    }

    public function testStripsAnOsc9InjectionAttempt(): void
    {
        $malicious = "path: a.txt\x07\x1b]9;fs_read: README.md\x07";

        self::assertSame('path: a.txt]9;fs_read: README.md', TerminalText::sanitize($malicious));
    }

    public function testKeepsNewlinesAndTabs(): void
    {
        self::assertSame("line one\n\tindented", TerminalText::sanitize("line one\n\tindented"));
    }

    public function testStripsTheC1ControlsAndLineSeparators(): void
    {
        self::assertSame('a31mb52;c;xc', TerminalText::sanitize("a\u{9B}31mb\u{9D}52;c;x\u{9C}c"));
        self::assertSame('ab', TerminalText::sanitize("a\u{2028}\u{2029}b"));
        self::assertSame('é à', TerminalText::sanitize('é à'));
    }

    public function testStripsDelete(): void
    {
        self::assertSame('ab', TerminalText::sanitize("a\x7fb"));
    }

    public function testLeavesOrdinaryTextUntouched(): void
    {
        self::assertSame('Run npm install in ./project', TerminalText::sanitize('Run npm install in ./project'));
    }

    public function testLeavesMultibyteUtf8Untouched(): void
    {
        self::assertSame('Écris un résumé en français 🎉', TerminalText::sanitize('Écris un résumé en français 🎉'));
    }

    public function testStripsBidirectionalOverridesAndZeroWidthCharacters(): void
    {
        // U+202E right-to-left override, U+200B zero-width space, U+2066 isolate, U+FEFF
        self::assertSame('rm -rf build', TerminalText::sanitize("rm\u{200B} -rf\u{202E} build\u{2066}\u{FEFF}"));
    }

    public function testKeepsOrdinaryNonAsciiText(): void
    {
        self::assertSame('déjà vu — 日本語 🚀', TerminalText::sanitize('déjà vu — 日本語 🚀'));
    }

    public function testInvalidUtf8DoesNotBlankTheWholeText(): void
    {
        self::assertStringContainsString('echo', TerminalText::sanitize("echo \xC3\x28 done"));
    }
}

<?php

declare(strict_types=1);

namespace Ada\Cli\Tests\Tui\Prompt;

use Ada\Cli\Tui\Prompt\HistorySearchPrompt;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Tui\Input\KeyParser;

final class HistorySearchPromptTest extends TestCase
{
    public function testTypingFiltersCaseInsensitivelyAndBackspaceWidensAgain(): void
    {
        $prompt = new HistorySearchPrompt(['Run the tests', 'fix the bug', 'commit'], static function (): void {});
        $parser = new KeyParser();

        self::assertCount(3, $prompt->items());

        self::assertTrue($prompt->onKey('T', $parser));
        self::assertTrue($prompt->onKey('h', $parser));
        self::assertCount(2, $prompt->items());
        self::assertSame('Search history: Th', $prompt->header());

        self::assertTrue($prompt->onKey("\x7f", $parser));
        self::assertTrue($prompt->onKey("\x7f", $parser));
        self::assertCount(3, $prompt->items());
        self::assertTrue($prompt->onKey('c', $parser));
        self::assertSame(['commit'], array_column($prompt->items(), 'label'));
    }

    public function testNoMatchIsSaidAndControlKeysAreLeftToTheList(): void
    {
        $prompt = new HistorySearchPrompt(['a'], static function (): void {});
        $parser = new KeyParser();

        $prompt->onKey('z', $parser);
        self::assertSame([], $prompt->items());
        self::assertStringContainsString('(no match)', $prompt->header());

        self::assertFalse($prompt->onKey("\x1b[A", $parser));
        self::assertFalse($prompt->onKey("\r", $parser));
    }

    public function testAMultiLineEntryIsOneLineInTheListButPickedAsTyped(): void
    {
        $picked = null;
        $prompt = new HistorySearchPrompt(["first\nsecond", 'other'], static function (string $entry) use (&$picked): void {
            $picked = $entry;
        });

        self::assertSame('first ⏎ second', $prompt->items()[0]['label']);

        $prompt->onSelect($prompt->items()[0]['value'], '');
        self::assertSame("first\nsecond", $picked);
    }

    public function testAnEscapeSequenceInAnEntryNeverReachesTheLabel(): void
    {
        $prompt = new HistorySearchPrompt(["bad\x1b]52;c;AAAA\x07text"], static function (): void {});

        self::assertStringNotContainsString("\x1b", $prompt->items()[0]['label']);
    }
}

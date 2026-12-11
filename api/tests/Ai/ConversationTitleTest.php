<?php

declare(strict_types=1);

/*
 * This file is part of the Ada application.
 *
 * (c) Loïc Sapone <loic@sapone.fr>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace App\Tests\Ai;

use App\Ai\ConversationTitle;
use PHPUnit\Framework\TestCase;

final class ConversationTitleTest extends TestCase
{
    public function testShortMessageIsReturnedAsIs(): void
    {
        $this->assertSame('How do I cook rice?', ConversationTitle::fromMessage('How do I cook rice?'));
    }

    public function testSurroundingWhitespaceIsTrimmed(): void
    {
        $this->assertSame('Hello world', ConversationTitle::fromMessage('  Hello world  '));
    }

    public function testMultilineMessageIsFlattenedToOneLine(): void
    {
        $this->assertSame('Hello world how are you?', ConversationTitle::fromMessage("Hello\nworld\n\nhow are you?"));
    }

    public function testEmptyMessageReturnsNull(): void
    {
        $this->assertNull(ConversationTitle::fromMessage(''));
    }

    public function testWhitespaceOnlyMessageReturnsNull(): void
    {
        $this->assertNull(ConversationTitle::fromMessage("   \n\t  "));
    }

    public function testLongMessageIsTruncatedAtTheLastWordBoundary(): void
    {
        $content = "This is a fairly long user message about tomorrow's weather forecast in Paris and London";

        $title = ConversationTitle::fromMessage($content);

        $this->assertSame("This is a fairly long user message about tomorrow's weather…", $title);
    }

    public function testFirstWordLongerThanTheLimitIsHardCut(): void
    {
        $content = 'https://example.com/very/long/path/that/keeps/going/on/and/on/forever/without/any/spaces here';

        $title = ConversationTitle::fromMessage($content);

        $this->assertSame('https://example.com/very/long/path/that/keeps/going/on/and/o…', $title);
    }

    public function testAnEarlySpaceTooCloseToTheStartIsNotUsedAsABreakPoint(): void
    {
        $content = 'Hi thisisaveryveryverylongwordwithnospacesinitatallreallylongyesindeedmore and more text';

        $title = ConversationTitle::fromMessage($content);

        $this->assertSame('Hi thisisaveryveryverylongwordwithnospacesinitatallreallylon…', $title);
    }
}

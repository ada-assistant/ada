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

namespace App\Tests\Channel\Slack;

use App\Channel\Slack\SlackText;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

final class SlackTextTest extends TestCase
{
    #[TestWith(['<@U0BOT> what is 1 &lt; 2 &amp; 3 &gt; 2?', 'what is 1 < 2 & 3 > 2?'])]
    #[TestWith(['see <https://example.com/a|the doc> and <https://example.com/b>', 'see the doc (https://example.com/a) and https://example.com/b'])]
    #[TestWith(['mail <mailto:a@example.com|a@example.com>', 'mail a@example.com'])]
    #[TestWith(['in <#C123|general> tell <!here> and <@U999>', 'in #general tell @here and <@U999>'])]
    public function testWhatAPersonWroteIsReadAsPlainText(string $slack, string $plain): void
    {
        self::assertSame($plain, SlackText::incoming($slack, 'U0BOT'));
    }

    public function testAnAnswerCannotNotifyAWholeChannel(): void
    {
        $quiet = SlackText::quiet('Hey <!channel>, <!here|here>, <!subteam^S123>, @channel and @Everyone: ask <@U999> or mail bob@here.example');

        self::assertStringNotContainsString('<!', $quiet);
        self::assertStringNotContainsString('@channel', $quiet);
        self::assertStringNotContainsString('@Everyone', $quiet);
        self::assertStringContainsString('<@U999>', $quiet, 'a person can still be named');
        self::assertSame('Plain text.', SlackText::quiet('Plain text.'));
    }
}

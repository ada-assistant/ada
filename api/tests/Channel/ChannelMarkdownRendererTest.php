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

namespace App\Tests\Channel;

use App\Channel\ChannelCapabilities;
use App\Channel\ChannelDialect;
use App\Channel\ChannelMarkdownRenderer;
use PHPUnit\Framework\TestCase;

final class ChannelMarkdownRendererTest extends TestCase
{
    private const array SOURCES = [
        ['name' => 'Release notes', 'reference' => 'https://example.com/notes', 'snippet' => '', 'index' => 1],
        ['name' => 'Never cited', 'reference' => 'https://example.com/other', 'snippet' => '', 'index' => 2],
        ['name' => 'A (draft) [v2]', 'reference' => 'https://example.com/a (b)', 'snippet' => '', 'index' => 3],
    ];

    public function testAnAnswerWithoutSourcesIsLeftAsItIs(): void
    {
        self::assertSame(['Hello **there**.'], $this->markdown('Hello **there**.')->chunks);
    }

    public function testCitedSourcesBecomeLinksAndAreListed(): void
    {
        $reply = $this->markdown('It shipped [1]. See also [3].', self::SOURCES, 'Sources');

        self::assertSame([
            "It shipped [[1]](https://example.com/notes). See also [[3]](https://example.com/a%20%28b%29).\n\n"
            ."**Sources**\n1. [Release notes](https://example.com/notes)\n3. [A (draft) (v2)](https://example.com/a%20%28b%29)",
        ], $reply->chunks);
    }

    public function testANumberInCodeIsNotACitation(): void
    {
        $reply = $this->markdown("Use `items[1]`:\n```php\n\$a[1] = 2;\n```\nDone [1].", self::SOURCES);

        self::assertStringContainsString('`items[1]`', $reply->chunks[0]);
        self::assertStringContainsString('$a[1] = 2;', $reply->chunks[0]);
        self::assertStringContainsString('Done [[1]](https://example.com/notes).', $reply->chunks[0]);
    }

    public function testASourceThatIsNotAWebAddressIsNeverALink(): void
    {
        $reply = $this->markdown('From your notes [1].', [['name' => 'x', 'reference' => 'javascript:alert(1)', 'index' => 1]]);

        self::assertSame(['From your notes [1].'], $reply->chunks);
    }

    public function testALongAnswerIsCutOnParagraphsWithinThePlatformLimit(): void
    {
        $paragraphs = array_map(static fn (int $i): string => \sprintf('Paragraph %d %s.', $i, str_repeat('word ', 20)), range(1, 6));

        $reply = new ChannelMarkdownRenderer()->render(implode("\n\n", $paragraphs), [], new ChannelCapabilities(maxLength: 300));

        self::assertGreaterThan(1, \count($reply->chunks));
        foreach ($reply->chunks as $chunk) {
            self::assertLessThanOrEqual(300, mb_strlen($chunk));
            self::assertStringStartsWith('Paragraph', $chunk);
        }
        self::assertSame(6, substr_count(implode("\n", $reply->chunks), 'Paragraph'));
    }

    public function testACodeBlockCutInTwoIsClosedAndOpenedAgain(): void
    {
        $code = "```php\n".implode("\n", array_map(static fn (int $i): string => \sprintf('$line%d = %d;', $i, $i), range(1, 40)))."\n```";

        $reply = new ChannelMarkdownRenderer()->render($code, [], new ChannelCapabilities(maxLength: 200));

        self::assertGreaterThan(1, \count($reply->chunks));
        foreach ($reply->chunks as $chunk) {
            self::assertLessThanOrEqual(200, mb_strlen($chunk));
            self::assertStringStartsWith('```php', $chunk);
            self::assertSame(0, substr_count($chunk, '```') % 2, 'every message closes the block it opens');
        }
    }

    public function testATextWithoutAnyBreakIsCutAtTheLimit(): void
    {
        $reply = new ChannelMarkdownRenderer()->render(str_repeat('é', 250), [], new ChannelCapabilities(maxLength: 100));

        self::assertSame(250, array_sum(array_map(mb_strlen(...), $reply->chunks)));
        self::assertLessThanOrEqual(100, max(array_map(mb_strlen(...), $reply->chunks)));
    }

    public function testAnHtmlPlatformGetsEscapedTextAndHtmlLinks(): void
    {
        $reply = new ChannelMarkdownRenderer()->render('1 < 2 & "ok" [1]', [['name' => 'A <b>', 'reference' => 'https://example.com/?a=1&b="2"', 'index' => 1]], new ChannelCapabilities(maxLength: 4096, dialect: ChannelDialect::HTML), 'Sources');

        self::assertSame([
            '1 &lt; 2 &amp; "ok" <a href="https://example.com/?a=1&amp;b=&quot;2&quot;">[1]</a>'
            ."\n\n<b>Sources</b>\n".'1. <a href="https://example.com/?a=1&amp;b=&quot;2&quot;">A &lt;b&gt;</a>',
        ], $reply->chunks);
    }

    public function testAnHtmlPlatformGetsEachMessageAsValidHtmlOnItsOwn(): void
    {
        $code = "```php\n".implode("\n", array_map(static fn (int $i): string => \sprintf('$line%d = %d;', $i, $i), range(1, 40)))."\n```";

        $reply = new ChannelMarkdownRenderer()->render($code, [], new ChannelCapabilities(maxLength: 200, dialect: ChannelDialect::HTML));

        self::assertGreaterThan(1, \count($reply->chunks));
        foreach ($reply->chunks as $chunk) {
            self::assertStringStartsWith('<pre><code class="language-php">', $chunk);
            self::assertStringEndsWith('</code></pre>', $chunk);
            self::assertLessThanOrEqual(200, mb_strlen(html_entity_decode(strip_tags($chunk))), 'the platform counts the text it shows');
        }
    }

    public function testAnEmptyAnswerIsStillOneMessage(): void
    {
        self::assertSame([''], $this->markdown('  ')->chunks);
    }

    /**
     * @param list<array{name: string, reference: string, snippet?: string, index?: int}> $sources
     */
    private function markdown(string $text, array $sources = [], string $label = 'Sources'): \App\Channel\RenderedReply
    {
        return new ChannelMarkdownRenderer()->render($text, $sources, new ChannelCapabilities(maxLength: 16000), $label);
    }
}

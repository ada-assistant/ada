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

use App\Channel\MarkdownChatHtml;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class MarkdownChatHtmlTest extends TestCase
{
    #[DataProvider('conversions')]
    public function testMarkdownBecomesTheHtmlAChatAppAccepts(string $markdown, string $html): void
    {
        self::assertSame($html, new MarkdownChatHtml()->convert($markdown));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function conversions(): iterable
    {
        yield 'plain text is escaped' => ['1 < 2 & <b>not bold</b>', '1 &lt; 2 &amp; &lt;b&gt;not bold&lt;/b&gt;'];
        yield 'bold, italic, strike' => ['**bold** and *italic* and _also_ and ~~gone~~', '<b>bold</b> and <i>italic</i> and <i>also</i> and <s>gone</s>'];
        yield 'underscores inside words are left alone' => ['the snake_case_name and 2*3*4', 'the snake_case_name and 2*3*4'];
        yield 'inline code keeps its content as it is' => ['Use `a < b && **c**` here', 'Use <code>a &lt; b &amp;&amp; **c**</code> here'];
        yield 'a code block with its language' => ["```php\n\$a = '<b>';\n```", "<pre><code class=\"language-php\">\$a = '&lt;b&gt;';</code></pre>"];
        yield 'a code block without language' => ["```\nplain *text*\n```", '<pre>plain *text*</pre>'];
        yield 'a code block left open' => ["```js\nlet a = 1;", '<pre><code class="language-js">let a = 1;</code></pre>'];
        yield 'a web link' => ['See [the **docs**](https://example.com/a?b=1&c=2).', 'See <a href="https://example.com/a?b=1&amp;c=2">the <b>docs</b></a>.'];
        yield 'another scheme is never a link' => ['[click](javascript:alert(1))', '[click](javascript:alert(1))'];
        yield 'a heading is bold' => ["## The **plan**\nText", "<b>The plan</b>\nText"];
        yield 'a list keeps bullets' => ["- one\n  - two **b**\n* three", "• one\n  • two <b>b</b>\n• three"];
        yield 'a numbered list is left as text' => ["1. one\n2. two", "1. one\n2. two"];
        yield 'a quote' => ["> first *line*\n> second\nafter", "<blockquote>first <i>line</i>\nsecond</blockquote>\nafter"];
        yield 'a rule' => ["above\n---\nbelow", "above\n———\nbelow"];
        yield 'a table stays aligned as text' => ["| a | b |\n|---|---|\n| 1 | **2** |\nafter", "<pre>| a | b |\n|---|---|\n| 1 | **2** |</pre>\nafter"];
        yield 'a quote in an attribute cannot break out' => ['[x](https://example.com/"onmouseover="a)', '<a href="https://example.com/&quot;onmouseover=&quot;a">x</a>'];
    }

    public function testNoTagEverComesFromTheText(): void
    {
        $html = new MarkdownChatHtml()->convert("<script>alert(1)</script> **<i>x</i>** [<b>y</b>](https://example.com) `<u>`\n> <a href=\"x\">");

        self::assertSame(0, preg_match('/<(?!\/?(?:b|i|s|code|pre|a|blockquote)\b)/', $html), $html);
        self::assertStringNotContainsString('<script', $html);
        self::assertStringNotContainsString('<a href="x"', $html);
    }
}

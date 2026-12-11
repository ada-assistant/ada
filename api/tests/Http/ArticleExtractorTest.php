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

namespace App\Tests\Http;

use App\Http\ArticleExtractor;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

final class ArticleExtractorTest extends TestCase
{
    private ArticleExtractor $extractor;

    protected function setUp(): void
    {
        $this->extractor = new ArticleExtractor(new NullLogger());
    }

    public function testExtractsReadableArticleText(): void
    {
        $html = '<html><body><nav>Home | About</nav><article><h1>Title</h1><p>'
            .str_repeat('This is the real article content that readability should keep. ', 10)
            .'</p></article><footer>Copyright 2026</footer></body></html>';

        [$text, $truncated] = $this->extractor->extract($html, 'https://example.com/article', 15_000);

        $this->assertStringContainsString('real article content', $text);
        $this->assertFalse($truncated);
    }

    public function testFallsBackToPlainStripOnUnparsableMarkup(): void
    {
        $html = '<div>not really an article, just <b>some</b> fragment</div>';

        [$text, $truncated] = $this->extractor->extract($html, 'https://example.com/', 15_000);

        $this->assertStringContainsString('some fragment', $text);
        $this->assertFalse($truncated);
    }

    public function testDropsScriptAndStyleContentInFallback(): void
    {
        $html = '<div><script>alert("noise")</script><style>.a{color:red}</style>Real text here</div>';

        [$text] = $this->extractor->extract($html, 'https://example.com/', 15_000);

        $this->assertStringNotContainsString('alert', $text);
        $this->assertStringNotContainsString('color:red', $text);
        $this->assertStringContainsString('Real text here', $text);
    }

    public function testTruncatesAtWordBoundaryWhenOverCap(): void
    {
        $html = '<p>'.str_repeat('word ', 100).'</p>';

        [$text, $truncated] = $this->extractor->extract($html, 'https://example.com/', 20);

        $this->assertTrue($truncated);
        $this->assertLessThanOrEqual(20, mb_strlen($text));
        $this->assertStringEndsNotWith('wor', $text);
    }

    public function testDoesNotTruncateWhenUnderCap(): void
    {
        $html = '<p>Short text.</p>';

        [, $truncated] = $this->extractor->extract($html, 'https://example.com/', 15_000);

        $this->assertFalse($truncated);
    }
}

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

namespace App\Tests\Feed;

use App\Entity\Feed;
use App\Feed\FeedReader;
use App\Http\GuardedFetcher;
use App\Http\SourceFetchException;
use App\Integration\SourceSyncRecorder;
use App\Repository\CalendarRepository;
use App\Repository\FeedRepository;
use App\Repository\McpConnectorRepository;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

final class FeedReaderTest extends TestCase
{
    private function reader(string $body, string $contentType = 'application/rss+xml', int $status = 200): FeedReader
    {
        $client = new MockHttpClient(new MockResponse($body, ['http_code' => $status, 'response_headers' => ['content-type' => $contentType]]));

        return new FeedReader(new NullLogger(), new GuardedFetcher($client), new SourceSyncRecorder($this->createStub(CalendarRepository::class), $this->createStub(FeedRepository::class), $this->createStub(McpConnectorRepository::class), new MockClock()));
    }

    private function feed(): Feed
    {
        return (new Feed())
            ->setLabel('Test')
            ->setUrl('https://1.1.1.1/feed.xml');
    }

    private function rss(string $items): string
    {
        return '<?xml version="1.0" encoding="UTF-8"?>'
            ."\n".'<rss version="2.0"><channel><title>Example</title><link>https://example.test</link><description>Example feed</description>'
            .$items
            .'</channel></rss>';
    }

    public function testParsesRssEntry(): void
    {
        $body = $this->rss(
            '<item>'
            .'<title>Hello world</title>'
            .'<link>https://example.test/hello</link>'
            .'<description><![CDATA[<p>Some <b>HTML</b> summary.</p>]]></description>'
            .'<pubDate>Wed, 01 Jul 2026 08:00:00 +0000</pubDate>'
            .'</item>'
        );

        $entries = $this->reader($body)->read($this->feed(), null, 20);

        $this->assertCount(1, $entries);
        $this->assertSame('Hello world', $entries[0]['title']);
        $this->assertSame('https://example.test/hello', $entries[0]['link']);
        // HTML is stripped from the summary.
        $this->assertSame('Some HTML summary.', $entries[0]['summary']);
        $this->assertStringStartsWith('2026-07-01', (string) $entries[0]['published']);
    }

    public function testParsesAtomEntry(): void
    {
        $body = '<?xml version="1.0" encoding="UTF-8"?>'
            .'<feed xmlns="http://www.w3.org/2005/Atom">'
            .'<title>Example</title><id>urn:example</id><updated>2026-07-01T08:00:00Z</updated>'
            .'<entry>'
            .'<title>Atom entry</title>'
            .'<link href="https://example.test/atom-entry"/>'
            .'<id>urn:example:1</id>'
            .'<updated>2026-07-01T09:30:00Z</updated>'
            .'<summary>An atom summary.</summary>'
            .'</entry>'
            .'</feed>';

        $entries = $this->reader($body, 'application/atom+xml')->read($this->feed(), null, 20);

        $this->assertCount(1, $entries);
        $this->assertSame('Atom entry', $entries[0]['title']);
        $this->assertSame('https://example.test/atom-entry', $entries[0]['link']);
    }

    public function testSinceFiltersOutOlderEntries(): void
    {
        $body = $this->rss(
            '<item><title>Old</title><link>https://example.test/old</link><pubDate>Mon, 29 Jun 2026 08:00:00 +0000</pubDate></item>'
            .'<item><title>New</title><link>https://example.test/new</link><pubDate>Wed, 01 Jul 2026 08:00:00 +0000</pubDate></item>'
        );

        $since = new \DateTimeImmutable('2026-07-01 00:00:00', new \DateTimeZone('UTC'));
        $entries = $this->reader($body)->read($this->feed(), $since, 20);

        $this->assertCount(1, $entries);
        $this->assertSame('New', $entries[0]['title']);
    }

    public function testLimitCapsTheNumberOfEntries(): void
    {
        $items = '';
        for ($i = 0; $i < 10; ++$i) {
            $items .= \sprintf('<item><title>Item %d</title><link>https://example.test/%d</link></item>', $i, $i);
        }

        $entries = $this->reader($this->rss($items))->read($this->feed(), null, 3);

        $this->assertCount(3, $entries);
    }

    public function testInvalidXmlThrowsRuntimeException(): void
    {
        $reader = $this->reader('not-a-feed');

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('valid RSS/Atom feed');

        $reader->validate($this->feed());
    }

    // --- Autodiscovery (discover) ---
    // A literal public IP base URL keeps the public-network client from touching DNS.

    public function testDiscoverFindsFeedLinksInHtml(): void
    {
        $html = '<html><head><title>My Site</title>'
            .'<link rel="alternate" type="application/rss+xml" href="/feed.xml" title="News">'
            .'</head><body>Hello</body></html>';

        $feeds = $this->reader($html, 'text/html')->discover('https://1.1.1.1/blog');

        $this->assertSame([['url' => 'https://1.1.1.1/feed.xml', 'title' => 'News']], $feeds);
    }

    public function testDiscoverFallsBackToPageTitleWhenLinkHasNoTitle(): void
    {
        $html = '<html><head><title>My Site</title>'
            .'<link rel="alternate" type="application/atom+xml" href="https://feeds.example.com/atom">'
            .'</head><body></body></html>';

        $feeds = $this->reader($html, 'text/html')->discover('https://1.1.1.1/');

        $this->assertSame([['url' => 'https://feeds.example.com/atom', 'title' => 'My Site']], $feeds);
    }

    public function testDiscoverReturnsSelfWhenUrlIsAlreadyAFeed(): void
    {
        $body = $this->rss('<item><title>x</title><link>https://example.test/x</link></item>');

        $feeds = $this->reader($body)->discover('https://1.1.1.1/feed.xml');

        $this->assertSame([['url' => 'https://1.1.1.1/feed.xml', 'title' => 'Example']], $feeds);
    }

    public function testDiscoverReturnsEmptyWhenHtmlHasNoFeed(): void
    {
        $html = '<html><head><title>No feed here</title></head><body>Nothing</body></html>';

        $this->assertSame([], $this->reader($html, 'text/html')->discover('https://1.1.1.1/'));
    }

    public function testDiscoverDeduplicatesAndKeepsAbsoluteLinks(): void
    {
        $html = '<html><head>'
            .'<link rel="alternate" type="application/rss+xml" href="https://a.example.com/feed" title="A">'
            .'<link rel="alternate" type="application/rss+xml" href="https://a.example.com/feed" title="A dup">'
            .'<link rel="alternate" type="application/atom+xml" href="//b.example.com/atom" title="B">'
            .'</head></html>';

        $feeds = $this->reader($html, 'text/html')->discover('https://1.1.1.1/');

        $this->assertSame([
            ['url' => 'https://a.example.com/feed', 'title' => 'A'],
            ['url' => 'https://b.example.com/atom', 'title' => 'B'],
        ], $feeds);
    }

    public function testAReadStampsTheNumberOfEntriesOnTheFeed(): void
    {
        $feed = $this->feed();
        $body = $this->rss('<item><title>a</title><link>https://example.test/a</link></item><item><title>b</title><link>https://example.test/b</link></item>');

        $this->reader($body)->read($feed, null, 1);

        self::assertNull($feed->getLastError());
        self::assertSame(2, $feed->getItemCount(), 'the whole feed is counted, not the page returned');
    }

    public function testAnHttpErrorIsStampedWithItsStatus(): void
    {
        $feed = $this->feed();

        try {
            $this->reader('', 'text/plain', 503)->validate($feed);
            self::fail('expected a SourceFetchException');
        } catch (SourceFetchException $e) {
            self::assertSame('HTTP 503', $e->getReason());
        }

        self::assertSame('HTTP 503', $feed->getLastError());
    }

    public function testADocumentThatIsNotAFeedIsStamped(): void
    {
        $feed = $this->feed();

        try {
            $this->reader('<html></html>')->validate($feed);
            self::fail('expected a SourceFetchException');
        } catch (SourceFetchException $e) {
            self::assertSame('invalid_document', $e->getReason());
        }
    }
}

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

namespace App\Tests\Tool\News;

use App\Ai\Citation\CitationRegistry;
use App\Tool\News\GoogleNewsFeedParser;
use App\Tool\News\GoogleNewsTool;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Contracts\HttpClient\HttpClientInterface;

final class GoogleNewsToolTest extends TestCase
{
    private function tool(HttpClientInterface $client): GoogleNewsTool
    {
        return new GoogleNewsTool(new GoogleNewsFeedParser($client, new MockClock()), new CitationRegistry());
    }

    /**
     * @param callable(string, string, array<string, mixed>): MockResponse $factory
     */
    private function clientCapturing(callable $factory): MockHttpClient
    {
        return new MockHttpClient($factory);
    }

    private function clientReturning(string $body): MockHttpClient
    {
        return new MockHttpClient(new MockResponse($body, ['response_headers' => ['content-type' => 'application/rss+xml']]));
    }

    /**
     * @param list<array{title: string, source: string, link?: string, pubDate?: string, cluster?: list<string>}> $items
     */
    private function rss(array $items): string
    {
        $xml = '<?xml version="1.0" encoding="UTF-8"?>'
            .'<rss version="2.0"><channel><title>Google News</title><link>https://news.google.com</link><description>Google News</description>';

        foreach ($items as $item) {
            $link = $item['link'] ?? 'https://news.google.com/rss/articles/'.substr(md5($item['title']), 0, 12);
            $pubDate = $item['pubDate'] ?? 'Sun, 16 Aug 2026 08:00:00 GMT';

            $description = '';
            foreach ($item['cluster'] ?? [] as $outlet) {
                $description .= \sprintf('<li><a href="%s">%s</a>&nbsp;<font color="#6f6f6f">%s</font></li>', $link, htmlspecialchars($item['title']), htmlspecialchars($outlet));
            }

            $xml .= '<item>'
                .\sprintf('<title>%s</title>', htmlspecialchars($item['title'].' - '.$item['source']))
                .\sprintf('<link>%s</link>', htmlspecialchars($link))
                .\sprintf('<guid isPermaLink="false">%s</guid>', htmlspecialchars(md5($item['title'])))
                .\sprintf('<pubDate>%s</pubDate>', htmlspecialchars($pubDate));

            // an item with no <source> is Google's "feed unavailable" sentinel — omit it to simulate that
            if ('' !== $item['source']) {
                $xml .= \sprintf('<source url="https://example.test">%s</source>', htmlspecialchars($item['source']));
            }

            if ('' !== $description) {
                $xml .= \sprintf('<description><![CDATA[<ol>%s</ol>]]></description>', $description);
            }

            $xml .= '</item>';
        }

        return $xml.'</channel></rss>';
    }

    private function oneItemXml(string $title, string $source): string
    {
        return $this->rss([['title' => $title, 'source' => $source]]);
    }

    // --- URL construction ---

    public function testHeadlinesBuildsTopStoriesUrl(): void
    {
        $captured = null;
        $client = $this->clientCapturing(function (string $method, string $url) use (&$captured): MockResponse {
            $captured = $url;

            return new MockResponse($this->oneItemXml('Foo', 'Le Monde'));
        });

        $this->tool($client)->headlines(country: 'fr');

        $this->assertSame('https://news.google.com/rss?hl=fr&gl=FR&ceid=FR%3Afr', $captured);
    }

    public function testHeadlinesBuildsLocalUrlWithEncodedLocation(): void
    {
        $captured = null;
        $client = $this->clientCapturing(function (string $method, string $url) use (&$captured): MockResponse {
            $captured = $url;

            return new MockResponse($this->oneItemXml('Foo', 'Ouest-France'));
        });

        $this->tool($client)->headlines(country: 'fr', location: 'Saint-Étienne');

        $this->assertSame(
            'https://news.google.com/rss/headlines/section/geo/Saint-%C3%89tienne?hl=fr&gl=FR&ceid=FR%3Afr',
            $captured,
        );
    }

    public function testHeadlinesBuildsTopicUrl(): void
    {
        $captured = null;
        $client = $this->clientCapturing(function (string $method, string $url) use (&$captured): MockResponse {
            $captured = $url;

            return new MockResponse($this->oneItemXml('Foo', 'ZDNet'));
        });

        $this->tool($client)->headlines(country: 'fr', topic: 'technology');

        $this->assertSame('https://news.google.com/rss/headlines/section/topic/TECHNOLOGY?hl=fr&gl=FR&ceid=FR%3Afr', $captured);
    }

    public function testLocationTakesPrecedenceOverTopic(): void
    {
        $captured = null;
        $client = $this->clientCapturing(function (string $method, string $url) use (&$captured): MockResponse {
            $captured = $url;

            return new MockResponse($this->oneItemXml('Foo', 'Ouest-France'));
        });

        $this->tool($client)->headlines(country: 'fr', location: 'Nantes', topic: 'sports');

        $this->assertStringContainsString('/geo/Nantes', $captured);
    }

    public function testUnknownTopicThrows(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        $this->tool($this->clientReturning(''))->headlines(topic: 'gossip');
    }

    public function testInvalidCountryThrows(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        $this->tool($this->clientReturning(''))->headlines(country: 'FRA');
    }

    // --- Title/source cleanup ---

    public function testStripsSourceSuffixFromTitle(): void
    {
        $result = $this->tool($this->clientReturning($this->oneItemXml('Breaking story', 'Le Monde.fr')))->headlines();

        $data = json_decode($result, true);

        $this->assertSame('Breaking story', $data['articles'][0]['title']);
        $this->assertSame('Le Monde.fr', $data['articles'][0]['source']);
    }

    public function testLeavesTitleUnchangedWhenNoSuffixMatches(): void
    {
        $body = $this->rss([['title' => 'Standalone headline', 'source' => 'Le Monde.fr']]);
        // rewrite the title without the " - source" suffix the helper adds by default
        $body = str_replace('<title>Standalone headline - Le Monde.fr</title>', '<title>Standalone headline</title>', $body);

        $result = $this->tool($this->clientReturning($body))->headlines();
        $data = json_decode($result, true);

        $this->assertSame('Standalone headline', $data['articles'][0]['title']);
    }

    // --- Cluster / sources_count ---

    public function testClusteredFeedReportsSourcesCountAndRelatedSources(): void
    {
        $body = $this->rss([[
            'title' => 'Heatwave grips the region',
            'source' => 'Le Monde.fr',
            'cluster' => ['Le Monde.fr', 'Le Figaro', 'franceinfo'],
        ]]);

        $result = $this->tool($this->clientReturning($body))->headlines();
        $data = json_decode($result, true);

        $this->assertTrue($data['clustered']);
        $this->assertSame(3, $data['articles'][0]['sources_count']);
        $this->assertSame(['Le Figaro', 'franceinfo'], $data['articles'][0]['related_sources']);
    }

    public function testUnclusteredFeedReportsClusteredFalse(): void
    {
        $body = $this->rss([['title' => 'Local story', 'source' => 'Ouest-France']]);

        $result = $this->tool($this->clientReturning($body))->headlines();
        $data = json_decode($result, true);

        $this->assertFalse($data['clustered']);
        $this->assertSame(1, $data['articles'][0]['sources_count']);
        $this->assertSame([], $data['articles'][0]['related_sources']);
    }

    // --- url stays out of the JSON, reaches the model only as a Source ---

    public function testUrlIsExcludedFromJsonButCarriedAsSource(): void
    {
        $body = $this->rss([['title' => 'Foo', 'source' => 'Le Monde.fr', 'link' => 'https://news.google.com/rss/articles/XYZ']]);

        $tool = $this->tool($this->clientReturning($body));
        $result = $tool->headlines();
        $data = json_decode($result, true);

        $this->assertArrayNotHasKey('url', $data['articles'][0]);

        $sources = iterator_to_array($tool->getSourceCollection());
        $this->assertCount(1, $sources);
        $this->assertSame('https://news.google.com/rss/articles/XYZ', $sources[0]->getReference());
    }

    public function testArticlesAreNumberedForCitation(): void
    {
        $body = $this->rss([
            ['title' => 'One', 'source' => 'A', 'link' => 'https://news.google.com/rss/articles/1'],
            ['title' => 'Two', 'source' => 'B', 'link' => 'https://news.google.com/rss/articles/2'],
        ]);

        $data = json_decode($this->tool($this->clientReturning($body))->headlines(), true);

        self::assertSame(['[1]', '[2]'], array_column($data['articles'], 'ref'));
    }

    // --- order is the ranking, never re-sorted ---

    public function testPreservesFeedOrderRatherThanSortingByDate(): void
    {
        $body = $this->rss([
            ['title' => 'First in feed', 'source' => 'A', 'pubDate' => 'Sun, 16 Aug 2026 06:00:00 GMT'],
            ['title' => 'Second in feed', 'source' => 'B', 'pubDate' => 'Sun, 16 Aug 2026 09:00:00 GMT'],
            ['title' => 'Third in feed', 'source' => 'C', 'pubDate' => 'Sun, 16 Aug 2026 07:00:00 GMT'],
        ]);

        $result = $this->tool($this->clientReturning($body))->headlines();
        $data = json_decode($result, true);

        $this->assertSame(
            ['First in feed', 'Second in feed', 'Third in feed'],
            array_column($data['articles'], 'title'),
        );
    }

    // --- exclude ---

    public function testExcludeMatchesCaseAndAccentInsensitively(): void
    {
        $body = $this->rss([
            ['title' => 'Résultats du LOTO du samedi', 'source' => 'BFM'],
            ['title' => 'Budget vote postponed', 'source' => 'Le Monde.fr'],
        ]);

        $result = $this->tool($this->clientReturning($body))->headlines(exclude: ['loto']);
        $data = json_decode($result, true);

        $this->assertCount(1, $data['articles']);
        $this->assertSame('Budget vote postponed', $data['articles'][0]['title']);
    }

    public function testExcludeMatchesOutletName(): void
    {
        $body = $this->rss([
            ['title' => 'Match report', 'source' => "L'Équipe"],
            ['title' => 'Budget vote postponed', 'source' => 'Le Monde.fr'],
        ]);

        $result = $this->tool($this->clientReturning($body))->headlines(exclude: ['equipe']);
        $data = json_decode($result, true);

        $this->assertCount(1, $data['articles']);
        $this->assertSame('Budget vote postponed', $data['articles'][0]['title']);
    }

    public function testExcludeIsAppliedBeforeMax(): void
    {
        $body = $this->rss([
            ['title' => 'Loto results', 'source' => 'A'],
            ['title' => 'Kept one', 'source' => 'B'],
            ['title' => 'Kept two', 'source' => 'C'],
        ]);

        $result = $this->tool($this->clientReturning($body))->headlines(exclude: ['loto'], max: 2);
        $data = json_decode($result, true);

        $this->assertSame(['Kept one', 'Kept two'], array_column($data['articles'], 'title'));
    }

    // --- max clamping ---

    public function testMaxIsClampedToUpperBound(): void
    {
        $items = [];
        for ($i = 0; $i < 45; ++$i) {
            $items[] = ['title' => \sprintf('Item %d', $i), 'source' => 'Source'];
        }

        $result = $this->tool($this->clientReturning($this->rss($items)))->headlines(max: 999);
        $data = json_decode($result, true);

        $this->assertCount(40, $data['articles']);
    }

    public function testMaxIsClampedToLowerBound(): void
    {
        $body = $this->rss([['title' => 'A', 'source' => 'X'], ['title' => 'B', 'source' => 'Y']]);

        $result = $this->tool($this->clientReturning($body))->headlines(max: 0);
        $data = json_decode($result, true);

        $this->assertCount(1, $data['articles']);
    }

    // --- search ---

    public function testSearchBuildsUrlWithQuery(): void
    {
        $captured = null;
        $client = $this->clientCapturing(function (string $method, string $url) use (&$captured): MockResponse {
            $captured = $url;

            return new MockResponse($this->oneItemXml('Result', 'Source'));
        });

        $this->tool($client)->search(q: 'intelligence artificielle');

        $this->assertSame('https://news.google.com/rss/search?q=intelligence+artificielle&hl=fr&gl=FR&ceid=FR%3Afr', $captured);
    }

    public function testSearchAppliesWhenWindow(): void
    {
        $captured = null;
        $client = $this->clientCapturing(function (string $method, string $url) use (&$captured): MockResponse {
            $captured = $url;

            return new MockResponse($this->oneItemXml('Result', 'Source'));
        });

        $this->tool($client)->search(q: 'ia', when: '1d');

        $this->assertStringContainsString('q=ia+when%3A1d', $captured);
    }

    // --- failure modes ---

    public function testUnavailableLocalFeedThrows(): void
    {
        // the sentinel: a single item with no <source>
        $body = $this->rss([['title' => "Ce flux n'est pas disponible.", 'source' => '']]);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Zzzqx');

        $this->tool($this->clientReturning($body))->headlines(location: 'Zzzqx');
    }

    public function testNonXmlBodyThrows(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('valid RSS feed');

        $this->tool($this->clientReturning('<!doctype html><html><body>Not a feed</body></html>'))->headlines(topic: 'world');
    }

    public function testAThrottledRequestIsTriedAgainAfterAPause(): void
    {
        $clock = new MockClock();
        $started = $clock->now();
        $client = new MockHttpClient([
            new MockResponse('', ['http_code' => 429]),
            new MockResponse($this->oneItemXml('Result', 'Source')),
        ]);

        $result = (new GoogleNewsTool(new GoogleNewsFeedParser($client, $clock), new CitationRegistry()))->headlines(topic: 'world');

        $this->assertStringContainsString('Result', $result);
        $this->assertSame(2, $client->getRequestsCount());
        $this->assertSame(2, $clock->now()->getTimestamp() - $started->getTimestamp());
    }

    public function testARequestStillThrottledFailsWithItsStatus(): void
    {
        $client = new MockHttpClient([new MockResponse('', ['http_code' => 429]), new MockResponse('', ['http_code' => 429])]);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Google News request failed (HTTP 429).');

        $this->tool($client)->headlines(topic: 'world');
    }
}

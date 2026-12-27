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

namespace App\Tool\News;

use Symfony\Component\Clock\ClockInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Fetches and parses a Google News RSS feed. Not built on App\Feed\FeedReader: that reader takes
 * an App\Entity\Feed rather than a bare URL, and its summarize() strip_tags()'s the description —
 * which here is not a summary but an HTML cluster of the outlets covering the same story, the
 * exact signal this tool exists to surface.
 */
final readonly class GoogleNewsFeedParser
{
    private const int THROTTLED_PAUSE = 2;

    public function __construct(
        private HttpClientInterface $httpClient,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @return list<array{title: string, source: string, link: string, published_at: ?string, sources_count: int, related_sources: list<string>}>
     */
    public function fetch(string $url, string $notFoundHint): array
    {
        $response = $this->httpClient->request('GET', $url, ['timeout' => 10, 'max_duration' => 20]);

        // Google throttles a burst (a briefing asks for several feeds in a row): the next try usually passes
        if (429 === $response->getStatusCode()) {
            $this->clock->sleep(self::THROTTLED_PAUSE);
            $response = $this->httpClient->request('GET', $url, ['timeout' => 10, 'max_duration' => 20]);
        }

        $body = $response->getContent(false);

        if ($response->getStatusCode() >= 400) {
            throw new \RuntimeException(\sprintf('Google News request failed (HTTP %d).', $response->getStatusCode()));
        }

        libxml_use_internal_errors(true);
        $document = simplexml_load_string($body);
        libxml_use_internal_errors(false);

        // an unknown topic segment still answers 200, but with an HTML page instead of the feed
        if (false === $document) {
            throw new \RuntimeException('Google News did not return a valid RSS feed for this request.');
        }

        $rawItems = $document->channel->item ?? [];
        $items = [];
        foreach ($rawItems as $item) {
            $source = trim((string) $item->source);

            // a feed with nothing to show (e.g. an unrecognised town) still returns one item,
            // but Google never attaches a <source> to it — real items always have one
            if ('' === $source) {
                continue;
            }

            $title = trim((string) $item->title);
            if (str_ends_with($title, ' - '.$source)) {
                $title = trim(substr($title, 0, -\strlen(' - '.$source)));
            }

            [$sourcesCount, $relatedSources] = $this->cluster((string) $item->description, $source);

            $items[] = [
                'title' => $title,
                'source' => $source,
                'link' => trim((string) $item->link),
                'published_at' => $this->parseDate((string) $item->pubDate),
                'sources_count' => $sourcesCount,
                'related_sources' => $relatedSources,
            ];
        }

        // the single-item, sourceless payload above is Google's own "unavailable feed" sentinel
        // (a real empty result set — e.g. a search with no matches — comes back with zero <item>s)
        if ([] === $items && 1 === \count($rawItems)) {
            throw new \RuntimeException($notFoundHint);
        }

        return $items;
    }

    private function parseDate(string $pubDate): ?string
    {
        if ('' === $pubDate) {
            return null;
        }

        try {
            return (new \DateTimeImmutable($pubDate))->format(\DateTimeInterface::RFC3339);
        } catch (\Exception) {
            return null;
        }
    }

    /**
     * The <description> is a same-story cluster capped at 5 outlets by Google, one <li> per
     * outlet (including this item's own) with its name in a grey <font>. Extracting it here,
     * next to the only place that understands this markup, rather than in the tool.
     *
     * @return array{0: int, 1: list<string>}
     */
    private function cluster(string $description, string $ownSource): array
    {
        if ('' === $description || false === preg_match_all('/color="#6f6f6f">([^<]+)<\/font>/', $description, $matches) || 0 === \count($matches[1])) {
            return [1, []];
        }

        $names = array_map(static fn (string $name): string => html_entity_decode(trim($name), \ENT_QUOTES | \ENT_HTML5), $matches[1]);
        $related = array_values(array_filter($names, static fn (string $name): bool => $name !== $ownSource));

        return [\count($names), $related];
    }
}

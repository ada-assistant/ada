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

namespace App\Feed;

use App\Entity\Feed;
use App\Http\GuardedFetcher;
use App\Http\SourceFetchException;
use App\Http\UrlRedactor;
use App\Integration\SourceSyncRecorder;
use Psr\Log\LoggerInterface;

final readonly class FeedReader
{
    private const int MAX_ENTRIES = 50;

    private const int MAX_SUMMARY_CHARS = 500;

    private const int MAX_DISCOVERED = 10;

    private const string ATOM_NS = 'http://www.w3.org/2005/Atom';

    private const string CONTENT_NS = 'http://purl.org/rss/1.0/modules/content/';

    private const string DC_NS = 'http://purl.org/dc/elements/1.1/';

    public function __construct(
        private LoggerInterface $logger,
        private GuardedFetcher $fetcher,
        private SourceSyncRecorder $syncRecorder,
    ) {
    }

    /**
     * @return list<array{url: string, title: string}>
     */
    public function discover(string $url): array
    {
        $url = trim($url);
        if (!preg_match('#^https?://#i', $url)) {
            $url = 'https://'.$url;
        }

        try {
            ['status' => $status, 'body' => $body] = $this->fetcher->get($url, ['Accept' => 'text/html, application/xhtml+xml, application/rss+xml, application/atom+xml, */*']);

            if (200 !== $status) {
                return [];
            }
        } catch (\Throwable $e) {
            $this->logger->info('Feed discovery request failed', ['host' => UrlRedactor::host($url), 'error' => UrlRedactor::scrub($e->getMessage(), $url)]);

            return [];
        }

        try {
            $parsed = $this->parseFeed($body);

            return [['url' => $url, 'title' => $parsed['title']]];
        } catch (\Throwable) {
            // not a feed — fall through to HTML autodiscovery
        }

        return $this->discoverInHtml($body, $url);
    }

    /**
     * @param \DateTimeImmutable|null $since keep only entries published on or after this instant
     *                                       (entries without a date are always kept)
     *
     * @return list<array<string, mixed>>
     */
    public function read(Feed $feed, ?\DateTimeImmutable $since, int $limit): array
    {
        $limit = clamp($limit, 1, self::MAX_ENTRIES);

        $parsed = $this->fetch($feed);

        $entries = [];
        foreach ($parsed['entries'] as $entry) {
            if (null !== $since && null !== $entry['published'] && $entry['published'] < $since->format(\DateTimeInterface::RFC3339)) {
                continue;
            }

            $entries[] = $entry;
            if (\count($entries) >= $limit) {
                break;
            }
        }

        return $entries;
    }

    public function validate(Feed $feed): void
    {
        $this->fetch($feed);
    }

    /**
     * @return array{title: string, entries: list<array{id: string, title: string, link: string, summary: string, published: ?string, author: ?string}>}
     */
    private function fetch(Feed $feed): array
    {
        try {
            $parsed = $this->download($feed);
        } catch (SourceFetchException $e) {
            $this->syncRecorder->failed($feed, $e->getReason());

            throw $e;
        }

        $this->syncRecorder->succeeded($feed, \count($parsed['entries']));

        return $parsed;
    }

    /**
     * @return array{title: string, entries: list<array{id: string, title: string, link: string, summary: string, published: ?string, author: ?string}>}
     */
    private function download(Feed $feed): array
    {
        $url = trim((string) $feed->getUrl());

        try {
            ['status' => $status, 'body' => $body] = $this->fetcher->get($url, ['Accept' => 'application/rss+xml, application/atom+xml, application/xml, text/xml, */*']);
        } catch (\Throwable $e) {
            // the exception is not attached: its message quotes the feed URL, which may carry a token
            $this->logger->warning('RSS feed request failed', [
                'feed' => $feed->getLabel(),
                'host' => UrlRedactor::host($url),
                'error_class' => $e::class,
                'error' => UrlRedactor::scrub($e->getMessage(), $url),
            ]);

            throw SourceFetchException::transport(\sprintf('Could not fetch the feed: %s', UrlRedactor::scrub($e->getMessage(), $url)), $e);
        }

        if (200 !== $status) {
            $this->logger->warning('RSS feed answered an unexpected status', ['feed' => $feed->getLabel(), 'host' => UrlRedactor::host($url), 'status' => $status]);

            throw new SourceFetchException(\sprintf('Could not fetch the feed (HTTP %d). Check the URL is a public RSS/Atom link.', $status), \sprintf('HTTP %d', $status));
        }

        try {
            return $this->parseFeed($body);
        } catch (\Throwable $e) {
            $this->logger->warning('RSS feed parsing failed', ['feed' => $feed->getLabel(), 'host' => UrlRedactor::host($url), 'error_class' => $e::class, 'exception' => $e]);

            throw new SourceFetchException('The URL did not return a valid RSS/Atom feed.', 'invalid_document', $e);
        }
    }

    /**
     * @return array{title: string, entries: list<array{id: string, title: string, link: string, summary: string, published: ?string, author: ?string}>}
     */
    private function parseFeed(string $body): array
    {
        $dom = new \DOMDocument();
        $previous = libxml_use_internal_errors(true);
        $loaded = @$dom->loadXML($body, \LIBXML_NONET);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        if (!$loaded || null === $dom->documentElement) {
            throw new \RuntimeException('The URL did not return a valid RSS/Atom feed.');
        }

        return match (strtolower($dom->documentElement->localName ?? '')) {
            'rss' => $this->parseRss($dom),
            'feed' => $this->parseAtom($dom),
            default => throw new \RuntimeException('The URL did not return a valid RSS/Atom feed.'),
        };
    }

    /**
     * @return array{title: string, entries: list<array{id: string, title: string, link: string, summary: string, published: ?string, author: ?string}>}
     */
    private function parseRss(\DOMDocument $dom): array
    {
        $xpath = new \DOMXPath($dom);
        $xpath->registerNamespace('content', self::CONTENT_NS);
        $xpath->registerNamespace('dc', self::DC_NS);

        $items = $xpath->query('//item');
        if (false === $items) {
            return ['title' => trim($this->xpathString($xpath, '/rss/channel/title')), 'entries' => []];
        }

        $entries = [];
        foreach ($items as $item) {
            if (!$item instanceof \DOMElement) {
                continue;
            }

            $link = $this->xpathString($xpath, 'link', $item);
            $guid = $this->xpathString($xpath, 'guid', $item);
            $description = $this->xpathString($xpath, 'description', $item);
            $content = $this->xpathString($xpath, 'content:encoded', $item);
            $creator = $this->xpathString($xpath, 'dc:creator', $item);
            $author = $this->xpathString($xpath, 'author', $item);

            $entries[] = [
                'id' => '' !== $guid ? $guid : $link,
                'title' => trim($this->xpathString($xpath, 'title', $item)),
                'link' => $link,
                'summary' => $this->summarize('' !== $description ? $description : $content),
                'published' => $this->parseDate($this->xpathString($xpath, 'pubDate', $item)),
                'author' => '' !== $creator ? $creator : ('' !== $author ? $author : null),
            ];
        }

        return [
            'title' => trim($this->xpathString($xpath, '/rss/channel/title')),
            'entries' => $entries,
        ];
    }

    /**
     * @return array{title: string, entries: list<array{id: string, title: string, link: string, summary: string, published: ?string, author: ?string}>}
     */
    private function parseAtom(\DOMDocument $dom): array
    {
        $xpath = new \DOMXPath($dom);
        $xpath->registerNamespace('atom', self::ATOM_NS);

        $entryNodes = $xpath->query('//atom:entry');
        if (false === $entryNodes) {
            return ['title' => trim($this->xpathString($xpath, '/atom:feed/atom:title')), 'entries' => []];
        }

        $entries = [];
        foreach ($entryNodes as $entry) {
            if (!$entry instanceof \DOMElement) {
                continue;
            }

            $summary = $this->xpathString($xpath, 'atom:summary', $entry);
            $content = $this->xpathString($xpath, 'atom:content', $entry);
            $published = $this->xpathString($xpath, 'atom:published', $entry);
            $updated = $this->xpathString($xpath, 'atom:updated', $entry);

            $entries[] = [
                'id' => $this->xpathString($xpath, 'atom:id', $entry),
                'title' => trim($this->xpathString($xpath, 'atom:title', $entry)),
                'link' => $this->xpathString($xpath, 'atom:link[@rel="alternate" or not(@rel)][1]/@href', $entry),
                'summary' => $this->summarize('' !== $summary ? $summary : $content),
                'published' => $this->parseDate('' !== $published ? $published : $updated),
                'author' => $this->nullIfEmpty($this->xpathString($xpath, 'atom:author/atom:name', $entry)),
            ];
        }

        return [
            'title' => trim($this->xpathString($xpath, '/atom:feed/atom:title')),
            'entries' => $entries,
        ];
    }

    private function xpathString(\DOMXPath $xpath, string $expression, ?\DOMElement $context = null): string
    {
        $result = $xpath->evaluate('string('.$expression.')', $context);

        return \is_string($result) ? trim($result) : '';
    }

    private function nullIfEmpty(string $value): ?string
    {
        return '' !== $value ? $value : null;
    }

    private function summarize(string $html): string
    {
        $text = trim(html_entity_decode(strip_tags($html), \ENT_QUOTES | \ENT_HTML5, 'UTF-8'));
        $text = (string) preg_replace('/\s+/', ' ', $text);

        if (mb_strlen($text) > self::MAX_SUMMARY_CHARS) {
            $text = mb_substr($text, 0, self::MAX_SUMMARY_CHARS).'…';
        }

        return $text;
    }

    // accepts both RFC 2822 (RSS pubDate) and ISO 8601 (Atom published/updated) — both parse natively
    private function parseDate(string $date): ?string
    {
        if ('' === $date) {
            return null;
        }

        try {
            return (new \DateTimeImmutable($date))->format(\DateTimeInterface::RFC3339);
        } catch (\Exception) {
            return null;
        }
    }

    /**
     * @return list<array{url: string, title: string}>
     */
    private function discoverInHtml(string $html, string $baseUrl): array
    {
        $dom = new \DOMDocument();
        $previous = libxml_use_internal_errors(true);
        // XML prologue forces UTF-8; NONET blocks external entity access
        $loaded = @$dom->loadHTML('<?xml encoding="UTF-8">'.$html, \LIBXML_NONET | \LIBXML_NOERROR);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        if (!$loaded) {
            return [];
        }

        $xpath = new \DOMXPath($dom);
        $pageTitle = $this->documentTitle($xpath);

        $feeds = [];
        $seen = [];
        $links = $xpath->query('//link');
        if (false === $links) {
            return [];
        }

        foreach ($links as $link) {
            if (!$link instanceof \DOMElement) {
                continue;
            }
            if ('alternate' !== strtolower(trim($link->getAttribute('rel')))) {
                continue;
            }
            $type = strtolower(trim($link->getAttribute('type')));
            if (!\in_array($type, ['application/rss+xml', 'application/atom+xml'], true)) {
                continue;
            }

            $href = trim($link->getAttribute('href'));
            $absolute = '' !== $href ? $this->absolutize($href, $baseUrl) : null;
            if (null === $absolute || isset($seen[$absolute])) {
                continue;
            }
            $seen[$absolute] = true;

            $title = trim($link->getAttribute('title'));
            $feeds[] = ['url' => $absolute, 'title' => '' !== $title ? $title : $pageTitle];

            if (\count($feeds) >= self::MAX_DISCOVERED) {
                break;
            }
        }

        return $feeds;
    }

    private function documentTitle(\DOMXPath $xpath): string
    {
        $nodes = $xpath->query('//title');
        $node = false !== $nodes ? $nodes->item(0) : null;

        return null !== $node ? trim($node->textContent) : '';
    }

    private function absolutize(string $href, string $base): ?string
    {
        if (preg_match('#^https?://#i', $href)) {
            return $href;
        }

        $parts = parse_url($base);
        if (false === $parts || !isset($parts['scheme'], $parts['host'])) {
            return null;
        }

        $origin = $parts['scheme'].'://'.$parts['host'].(isset($parts['port']) ? ':'.$parts['port'] : '');

        if (str_starts_with($href, '//')) {
            return $parts['scheme'].':'.$href;
        }

        if (str_starts_with($href, '/')) {
            return $origin.$href;
        }

        $basePath = $parts['path'] ?? '/';
        $slash = strrpos($basePath, '/');
        $dir = false !== $slash ? substr($basePath, 0, $slash + 1) : '/';

        return $origin.$dir.$href;
    }
}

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

namespace App\Http;

use Psr\Log\LoggerInterface;
use Readability\Readability;

/**
 * Turns a fetched HTML page into plain article text, so a model reads the content instead of
 * markup/nav/ads. Readability does the heavy lifting (same engine graby uses internally); a
 * regex-based fallback covers what it can't parse (listings, error pages, malformed markup).
 */
final readonly class ArticleExtractor
{
    // regex/DOM over a multi-MB document is expensive and pointless — cut the input first
    private const int MAX_INPUT_BYTES = 2_000_000;

    private const string DROP_ELEMENTS = 'script|style|noscript|svg|head|template|iframe|object|canvas';

    private const string BLOCK_ELEMENTS = 'p|div|li|tr|h[1-6]|section|article|header|footer|blockquote|pre';

    public function __construct(
        private LoggerInterface $logger,
    ) {
    }

    /**
     * @return array{0: string, 1: bool} [text, truncated]
     */
    public function extract(string $html, string $url, int $maxChars): array
    {
        if (\strlen($html) > self::MAX_INPUT_BYTES) {
            $html = substr($html, 0, self::MAX_INPUT_BYTES);
        }

        $text = $this->readable($html, $url) ?? $this->fallback($html);

        return $this->cap($text, $maxChars);
    }

    private function readable(string $html, string $url): ?string
    {
        try {
            // useTidy: true — Readability itself checks function_exists('tidy_parse_string')
            // and silently falls back to plain libxml parsing when ext-tidy isn't loaded
            $readability = new Readability($html, $url, 'libxml', true);
            if (!$readability->init()) {
                return null;
            }

            $text = trim($readability->getContent()->textContent);

            return '' !== $text ? $text : null;
        } catch (\Throwable $e) {
            // wild HTML in the wild — never let extraction fail the tool call
            $this->logger->debug('Readability extraction failed, falling back to plain strip.', ['host' => UrlRedactor::host($url), 'error' => $e->getMessage()]);

            return null;
        }
    }

    // same approach as FeedReader::summarize(), but drops noise elements first since a full
    // page (unlike an RSS <description>) carries scripts/styles/nav that strip_tags would keep as text
    private function fallback(string $html): string
    {
        $text = $this->replace('#<('.self::DROP_ELEMENTS.')\b[^>]*>.*?</\1\s*>#is', ' ', $html);
        $text = $this->replace('#<!--.*?-->#s', ' ', $text);
        // preserve paragraph structure: without this the whole page collapses to one line
        $text = $this->replace('#<br\s*/?>#i', "\n", $text);
        $text = $this->replace('#</?('.self::BLOCK_ELEMENTS.')\b[^>]*>#i', "\n", $text);

        $text = html_entity_decode(strip_tags($text), \ENT_QUOTES | \ENT_HTML5, 'UTF-8');

        $text = $this->replace('/[^\S\n]+/u', ' ', $text);
        $text = $this->replace('/\n[ ]*/', "\n", $text);
        $text = $this->replace('/\n{3,}/', "\n\n", $text);

        return trim($text);
    }

    /**
     * @return array{0: string, 1: bool} [text, truncated]
     */
    private function cap(string $text, int $maxChars): array
    {
        if (mb_strlen($text) <= $maxChars) {
            return [$text, false];
        }

        $cut = mb_substr($text, 0, $maxChars);
        $lastSpace = mb_strrpos($cut, ' ');

        return [false !== $lastSpace ? mb_substr($cut, 0, $lastSpace) : $cut, true];
    }

    // preg_replace returns null on a backtrack/JIT failure; degrade to the input instead of ''
    private function replace(string $pattern, string $replacement, string $subject): string
    {
        return preg_replace($pattern, $replacement, $subject) ?? $subject;
    }
}

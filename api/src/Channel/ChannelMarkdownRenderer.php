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

namespace App\Channel;

use App\Ai\Citation\CitedSources;

/**
 * Ada's Markdown answer as a messaging app can show it: the `[n]` it cites become links with a
 * list of sources, and the whole is cut to what one message of the platform holds.
 *
 * @phpstan-type Source array{name: string, reference: string, snippet?: string, index?: int, host?: string}
 */
final readonly class ChannelMarkdownRenderer
{
    private const string CODE = '/```.*?(?:```|$)|`[^`\n]*`/s';

    /**
     * @param list<Source> $sources
     */
    public function render(string $markdown, array $sources, ChannelCapabilities $capabilities, string $sourcesLabel = 'Sources'): RenderedReply
    {
        $html = ChannelDialect::HTML === $capabilities->dialect;
        $cited = $this->cited($markdown, $sources);
        $body = $html ? htmlspecialchars($markdown, \ENT_NOQUOTES | \ENT_SUBSTITUTE) : $markdown;

        if ([] !== $cited) {
            $body = $this->linkCitations($body, $cited, $html);
            $lines = [];
            foreach ($cited as $index => $source) {
                $lines[] = $html
                    ? \sprintf('%d. <a href="%s">%s</a>', $index, htmlspecialchars($source['reference'], \ENT_QUOTES), htmlspecialchars($source['name'], \ENT_NOQUOTES))
                    : \sprintf('%d. [%s](%s)', $index, self::linkText($source['name']), self::linkTarget($source['reference']));
            }
            $body .= "\n\n".($html ? '<b>'.htmlspecialchars($sourcesLabel, \ENT_NOQUOTES).'</b>' : '**'.$sourcesLabel.'**')."\n".implode("\n", $lines);
        }

        $chunks = $this->split(trim($body), max(1, $capabilities->maxLength), !$html);

        return new RenderedReply([] === $chunks ? [''] : $chunks);
    }

    /**
     * Only web addresses become links: a source may be a file or an id, and another scheme is never offered to a click.
     *
     * @param list<Source> $sources
     *
     * @return array<int, Source> by citation number
     */
    private function cited(string $markdown, array $sources): array
    {
        $indexed = [];
        foreach ($sources as $position => $source) {
            $indexed[] = [...$source, 'index' => $source['index'] ?? $position + 1];
        }

        $cited = [];
        foreach (CitedSources::filter($markdown, $indexed) as $source) {
            if (1 === preg_match('#^https?://#i', $source['reference'])) {
                $cited[$source['index']] = $source;
            }
        }
        ksort($cited);

        return $cited;
    }

    /**
     * @param array<int, Source> $cited
     */
    private function linkCitations(string $body, array $cited, bool $html): string
    {
        $link = static function (array $m) use ($cited, $html): string {
            $source = $cited[(int) $m[1]] ?? null;
            if (null === $source) {
                return $m[0];
            }

            return $html
                ? \sprintf('<a href="%s">[%d]</a>', htmlspecialchars($source['reference'], \ENT_QUOTES), $m[1])
                : \sprintf('[[%d]](%s)', $m[1], self::linkTarget($source['reference']));
        };

        // code is left alone: a "[1]" there is an array index, not a citation
        $parts = preg_split(self::CODE, $body, -1, \PREG_SPLIT_OFFSET_CAPTURE) ?: [[$body, 0]];
        preg_match_all(self::CODE, $body, $code);
        $out = '';
        foreach ($parts as $i => [$text]) {
            $out .= preg_replace_callback('/\[(\d{1,3})\](?!\()/', $link, $text).($code[0][$i] ?? '');
        }

        return $out;
    }

    private static function linkText(string $text): string
    {
        return str_replace(['[', ']', "\n"], ['(', ')', ' '], $text);
    }

    private static function linkTarget(string $url): string
    {
        return str_replace([' ', '(', ')', "\n"], ['%20', '%28', '%29', ''], $url);
    }

    /**
     * Cuts on a paragraph, then a line, then a word; a code block cut in two is closed and opened again.
     *
     * @return list<string>
     */
    private function split(string $text, int $max, bool $fences): array
    {
        $chunks = [];
        $openFence = null;

        while ('' !== $text) {
            $prefix = null === $openFence ? '' : $openFence."\n";
            // room to close a block left open
            $room = $max - mb_strlen($prefix) - ($fences ? 4 : 0);
            if ($room < 1) {
                $prefix = '';
                $room = $max;
            }

            if (mb_strlen($text) <= $room) {
                $chunks[] = $prefix.$text;
                break;
            }

            $window = mb_substr($text, 0, $room);
            $cut = false;
            foreach (["\n\n", "\n", ' '] as $separator) {
                $at = mb_strrpos($window, $separator);
                // not so early that a message would hold almost nothing
                if (false !== $at && $at >= intdiv($room, 3)) {
                    $cut = $at;
                    break;
                }
            }
            $piece = false === $cut ? $window : mb_substr($text, 0, $cut);
            $text = ltrim(mb_substr($text, mb_strlen($piece)), "\n ");

            $chunk = $prefix.$piece;
            if ($fences) {
                $openFence = $this->fenceLeftOpen($chunk);
                if (null !== $openFence) {
                    $chunk .= "\n```";
                }
            }
            $chunks[] = $chunk;
        }

        return $chunks;
    }

    // the opening line of a code block the chunk does not close, e.g. "```php"
    private function fenceLeftOpen(string $chunk): ?string
    {
        $open = null;
        foreach (explode("\n", $chunk) as $line) {
            if (1 === preg_match('/^\s*```(\S*)\s*$/', $line, $m)) {
                $open = null === $open ? '```'.$m[1] : null;
            }
        }

        return $open;
    }
}

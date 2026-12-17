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

/**
 * Markdown as the small HTML a chat app accepts (Telegram's: b, i, s, code, pre, a, blockquote).
 * Everything that is not one of those is kept as readable text: a heading becomes bold, a list
 * keeps its bullets, a table stays aligned in a preformatted block. Whatever the model wrote is
 * escaped first, so no tag ever comes from its text.
 */
final readonly class MarkdownChatHtml
{
    public function convert(string $markdown): string
    {
        $kept = [];
        $keep = static function (string $html) use (&$kept): string {
            $kept[] = $html;

            return "\x00".(\count($kept) - 1)."\x00";
        };
        $escape = static fn (string $text): string => htmlspecialchars($text, \ENT_NOQUOTES | \ENT_SUBSTITUTE);

        // what must not be touched again is set aside first: code, then tables, then links
        $text = (string) preg_replace_callback('/^```([A-Za-z0-9_+-]*)[^\n]*\n(.*?)(?:\n```[ \t]*$|\z)/ms', static fn (array $m): string => $keep(
            '' !== $m[1]
                ? \sprintf('<pre><code class="language-%s">%s</code></pre>', $m[1], $escape($m[2]))
                : '<pre>'.$escape($m[2]).'</pre>',
        ), $markdown);
        $text = (string) preg_replace_callback('/`([^`\n]+)`/', static fn (array $m): string => $keep('<code>'.$escape($m[1]).'</code>'), $text);
        $text = (string) preg_replace_callback('/(?:^\|[^\n]*\|[ \t]*(?:\n|\z)){2,}/m', static fn (array $m): string => $keep('<pre>'.$escape(rtrim($m[0], "\n")).'</pre>')."\n", $text);
        $text = (string) preg_replace_callback('/\[((?:[^\[\]\n]|\[[^\]\n]*\])+)\]\((https?:\/\/[^\s)]+)\)/i', fn (array $m): string => $keep(
            \sprintf('<a href="%s">%s</a>', htmlspecialchars($m[2], \ENT_QUOTES | \ENT_SUBSTITUTE), $this->inline($escape($m[1]))),
        ), $text);

        $lines = [];
        $quote = [];
        foreach (explode("\n", $escape($text)) as $line) {
            if (1 === preg_match('/^&gt; ?(.*)$/', $line, $m)) {
                $quote[] = $this->inline($m[1]);
                continue;
            }
            if ([] !== $quote) {
                $lines[] = '<blockquote>'.implode("\n", $quote).'</blockquote>';
                $quote = [];
            }

            $lines[] = match (true) {
                1 === preg_match('/^#{1,6}\s+(.+?)\s*#*$/', $line, $m) => '<b>'.$this->inline($m[1], false).'</b>',
                1 === preg_match('/^(\s*)[-*+]\s+(.*)$/', $line, $m) => $m[1].'• '.$this->inline($m[2]),
                1 === preg_match('/^\s*(?:-{3,}|\*{3,}|_{3,})\s*$/', $line) => '———',
                default => $this->inline($line),
            };
        }
        if ([] !== $quote) {
            $lines[] = '<blockquote>'.implode("\n", $quote).'</blockquote>';
        }

        return (string) preg_replace_callback('/\x00(\d+)\x00/', static fn (array $m): string => $kept[(int) $m[1]] ?? '', implode("\n", $lines));
    }

    // emphasis only: the text is already escaped, and code and links are placeholders by now
    private function inline(string $text, bool $bold = true): string
    {
        if ($bold) {
            $text = (string) preg_replace('/\*\*(?=\S)(.+?)(?<=\S)\*\*/s', '<b>$1</b>', $text);
            $text = (string) preg_replace('/(?<![\w_])__(?=\S)(.+?)(?<=\S)__(?![\w_])/s', '<b>$1</b>', $text);
        } else {
            $text = str_replace(['**', '__'], '', $text);
        }
        $text = (string) preg_replace('/~~(?=\S)(.+?)(?<=\S)~~/s', '<s>$1</s>', $text);
        $text = (string) preg_replace('/(?<![\w*])\*(?=[^\s*])([^*\n]+?)(?<=[^\s*])\*(?![\w*])/', '<i>$1</i>', $text);

        return (string) preg_replace('/(?<![\w_])_(?=[^\s_])([^_\n]+?)(?<=[^\s_])_(?![\w_])/', '<i>$1</i>', $text);
    }
}

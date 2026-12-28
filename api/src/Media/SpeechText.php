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

namespace App\Media;

/**
 * What of an answer is read aloud: its sentences, without what only the eye reads (code, tables, formulas,
 * addresses, citation marks, Markdown's own signs), cut at the end of a sentence when it is too long.
 */
final class SpeechText
{
    private const array REMOVED = [
        // fenced code, closed or still open at the end
        '/^[ \t]*(`{3,}|~{3,})[^\n]*\n.*?(^[ \t]*\1[ \t]*$|\z)/msu',
        '/\$\$.*?\$\$/su',
        '/\\\\\[.*?\\\\\]/su',
        '/\\\\\(.*?\\\\\)/su',
        // a table row, its separator included
        '/^[ \t]*\|.*\|[ \t]*$/mu',
        // a rule
        '/^[ \t]*([-*_])([ \t]*\1){2,}[ \t]*$/mu',
        '/<[a-zA-Z\/!][^>\n]*>/u',
    ];

    private const array REWRITTEN = [
        // an image is its caption, a link its text
        '/!?\[([^\]\n]*)\]\([^)\n]*\)/u' => '$1',
        // citation marks: [3], [1, 2], [^1]
        '/\[\^?\d+(\s*,\s*\d+)*\]/u' => '',
        '/\bhttps?:\/\/[^\s<>)\]]+/iu' => '',
        // headings, quotes, bullets and numbers at the start of a line
        '/^[ \t]*(#{1,6}[ \t]+|>[ \t]?|[-*+][ \t]+(\[[ xX]\][ \t]+)?|\d+[.)][ \t]+)/mu' => '',
        '/(\*\*|__|~~)(?=\S)(.+?)(?<=\S)\1/su' => '$2',
        '/(?<![\w*])([*_])(?=\S)(.+?)(?<=\S)\1(?![\w*])/su' => '$2',
        '/`+([^`\n]*)`+/u' => '$1',
    ];

    /**
     * @return array{text: string, truncated: bool}
     */
    public static function of(string $markdown, int $maxChars): array
    {
        $text = str_replace("\r\n", "\n", $markdown);
        $text = (string) preg_replace(self::REMOVED, '', $text);
        $text = (string) preg_replace(array_keys(self::REWRITTEN), array_values(self::REWRITTEN), $text);
        // one blank line between paragraphs, no run of spaces: a voice pauses on the first and stumbles on the second
        $text = (string) preg_replace(['/[ \t]+/u', '/ ?\n ?/u', '/\n{2,}/u'], [' ', "\n", "\n\n"], $text);
        $text = trim($text);

        if (mb_strlen($text) <= $maxChars) {
            return ['text' => $text, 'truncated' => false];
        }

        $head = mb_substr($text, 0, $maxChars);
        // the last sentence that fits; a text with none in its second half is cut at a word
        if (1 === preg_match('/^.*[.!?…。](?=\s|$)/su', $head, $match) && mb_strlen($match[0]) >= $maxChars / 2) {
            return ['text' => trim($match[0]), 'truncated' => true];
        }

        return ['text' => trim((string) preg_replace('/\s+\S*$/u', '', $head)), 'truncated' => true];
    }
}

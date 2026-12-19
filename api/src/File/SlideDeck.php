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

namespace App\File;

/**
 * A slides artifact read as slides: Markdown cut on the lines holding only "---", an optional first block
 * of settings, and the speaker's notes after a "Note:" line. The web app reads it the same way
 * (frontend/src/lib/slides.ts): the two must agree on where a slide ends.
 */
final readonly class SlideDeck
{
    public const array THEMES = ['light', 'dark', 'brand'];

    // what an export renders: past it a deck is a document, and a renderer's time and memory are the server's
    public const int MAX_SLIDES = 200;

    /**
     * @param list<array{markdown: string, notes: string}> $slides
     */
    private function __construct(
        public string $theme,
        public array $slides,
    ) {
    }

    public static function parse(string $source): self
    {
        $blocks = [[]];
        $fenced = false;
        foreach (explode("\n", str_replace(["\r\n", "\r"], "\n", $source)) as $line) {
            if (1 === preg_match('/^\s*(`{3,}|~{3,})/', $line)) {
                $fenced = !$fenced;
            }
            // a rule inside a code block is code, not the end of a slide
            if (!$fenced && 1 === preg_match('/^---\s*$/', $line)) {
                $blocks[] = [];
                continue;
            }
            $blocks[array_key_last($blocks)][] = $line;
        }

        $theme = 'light';
        // settings sit between two rules at the very top: an empty first block, then "key: value" lines only
        if (\count($blocks) > 2 && '' === trim(implode('', $blocks[0])) && null !== $settings = self::settings($blocks[1])) {
            $theme = \in_array($settings['theme'] ?? '', self::THEMES, true) ? $settings['theme'] : $theme;
            $blocks = \array_slice($blocks, 2);
        }

        $slides = [];
        foreach ($blocks as $lines) {
            $notes = [];
            foreach ($lines as $index => $line) {
                // the rich editor may escape the colon when it writes the mark back
                if (1 === preg_match('/^Notes?\\\\?:\s*$/i', $line)) {
                    $notes = \array_slice($lines, $index + 1);
                    $lines = \array_slice($lines, 0, $index);
                    break;
                }
            }
            $markdown = trim(implode("\n", $lines));
            if ('' !== $markdown) {
                $slides[] = ['markdown' => $markdown, 'notes' => trim(implode("\n", $notes))];
            }
        }

        return new self($theme, $slides);
    }

    /**
     * @param list<string> $lines
     *
     * @return array<string, string>|null null when the block is not settings but a slide
     */
    private static function settings(array $lines): ?array
    {
        $settings = [];
        foreach ($lines as $line) {
            if ('' === trim($line)) {
                continue;
            }
            if (1 !== preg_match('/^([a-z_]+):\s*(\S.*)$/', $line, $match)) {
                return null;
            }
            $settings[$match[1]] = trim($match[2]);
        }

        return [] === $settings ? null : $settings;
    }
}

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

namespace App\Attachment\Extractor;

/**
 * The text gathered from a document read as a stream: the reader stops as soon as it is full.
 */
final class ExtractedText
{
    private string $text = '';
    private int $length = 0;

    public function __construct(private readonly int $maxChars)
    {
    }

    public function add(string $text): void
    {
        $this->text .= $text;
        $this->length += mb_strlen($text);
    }

    public function isFull(): bool
    {
        return $this->length > $this->maxChars;
    }

    /**
     * @return array{0: string, 1: bool}
     */
    public function result(): array
    {
        $text = trim((string) preg_replace(['/ +\t/', "/[ \t]+\n/", "/\n{3,}/"], ["\t", "\n", "\n\n"], $this->text));

        return mb_strlen($text) > $this->maxChars ? [mb_substr($text, 0, $this->maxChars), true] : [$text, false];
    }

    // one cell of a table rendered as tab-separated lines
    public static function cell(string $value): string
    {
        return trim((string) preg_replace('/\s+/', ' ', $value));
    }

    /**
     * @param array<int, string> $cells by column index, gaps allowed
     */
    public function addRow(array $cells): void
    {
        $cells = array_filter($cells, static fn (string $cell): bool => '' !== $cell);
        if ([] === $cells) {
            return;
        }

        $line = '';
        for ($column = 0, $last = max(array_keys($cells)); $column <= $last; ++$column) {
            $line .= ($column > 0 ? "\t" : '').($cells[$column] ?? '');
        }
        $this->add($line."\n");
    }
}

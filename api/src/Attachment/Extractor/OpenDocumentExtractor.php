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

use App\Attachment\OfficeFormat;

/**
 * The text of an OpenDocument text or spreadsheet (odt, ods). A table is rendered as tab-separated
 * lines, and each sheet of a spreadsheet comes under its name.
 */
final readonly class OpenDocumentExtractor implements TextExtractorInterface
{
    // a sheet pads its rows with one cell "repeated" up to the last column
    private const int MAX_REPEAT = 256;

    public function supports(string $mime): bool
    {
        return \in_array(OfficeFormat::tryFrom($mime), [OfficeFormat::Odt, OfficeFormat::Ods], true);
    }

    public function extract(string $path, int $maxChars): array
    {
        $document = ZipDocument::open($path);
        if (!\in_array($document->format(), [OfficeFormat::Odt, OfficeFormat::Ods], true)) {
            throw new \RuntimeException('Not an OpenDocument file.');
        }

        $text = new ExtractedText($maxChars);
        $spreadsheet = false;
        $paragraphs = 0;
        $row = [];
        $cell = null;
        $repeat = 1;

        foreach ($document->nodes('content.xml') as $node) {
            $name = $node->name;
            if (\XMLReader::ELEMENT === $node->nodeType) {
                if ('office:spreadsheet' === $name) {
                    $spreadsheet = true;
                } elseif ('table:table' === $name && $spreadsheet) {
                    $text->add(\sprintf("\n\nSheet: %s\n", ExtractedText::cell((string) $node->getAttribute('table:name'))));
                } elseif ('table:table-row' === $name) {
                    $row = [];
                } elseif ('table:table-cell' === $name || 'table:covered-table-cell' === $name) {
                    $repeat = max(1, min(self::MAX_REPEAT, (int) $node->getAttribute('table:number-columns-repeated')));
                    if ($node->isEmptyElement) {
                        array_push($row, ...array_fill(0, $repeat, ''));
                    } elseif (null === $cell) {
                        $cell = '';
                    }
                } elseif ('text:p' === $name || 'text:h' === $name) {
                    ++$paragraphs;
                } elseif ($paragraphs > 0) {
                    $piece = match ($name) {
                        'text:tab' => "\t",
                        'text:line-break' => "\n",
                        'text:s' => str_repeat(' ', max(1, min(self::MAX_REPEAT, (int) $node->getAttribute('text:c')))),
                        default => '',
                    };
                    null === $cell ? $text->add($piece) : $cell .= $piece;
                }
            } elseif (\XMLReader::END_ELEMENT === $node->nodeType) {
                if ('text:p' === $name || 'text:h' === $name) {
                    $paragraphs = max(0, $paragraphs - 1);
                    null === $cell ? $text->add("\n") : $cell .= ' ';
                } elseif ('table:table-cell' === $name && null !== $cell) {
                    array_push($row, ...array_fill(0, $repeat, ExtractedText::cell($cell)));
                    $cell = null;
                } elseif ('table:table-row' === $name) {
                    $text->addRow($row);
                    $row = [];
                }
            } elseif ($paragraphs > 0 && \in_array($node->nodeType, [\XMLReader::TEXT, \XMLReader::CDATA, \XMLReader::SIGNIFICANT_WHITESPACE], true)) {
                null === $cell ? $text->add($node->value) : $cell .= $node->value;
            }
            if ($text->isFull()) {
                break;
            }
        }

        return $text->result();
    }
}

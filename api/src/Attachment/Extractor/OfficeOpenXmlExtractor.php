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
 * The text of a Word, Excel or PowerPoint file (docx, xlsx, pptx). A workbook becomes one tab-separated
 * table per sheet, under the sheet's name; a date stays the serial number the file stores.
 */
final readonly class OfficeOpenXmlExtractor implements TextExtractorInterface
{
    private const string RELATIONSHIPS = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships';
    private const int MAX_SHARED_STRING_BYTES = 8 * 1024 * 1024;
    private const int MAX_COLUMN = 16383;

    public function supports(string $mime): bool
    {
        return \in_array(OfficeFormat::tryFrom($mime), [OfficeFormat::Docx, OfficeFormat::Xlsx, OfficeFormat::Pptx], true);
    }

    public function extract(string $path, int $maxChars): array
    {
        $document = ZipDocument::open($path);
        $text = new ExtractedText($maxChars);

        match ($document->format()) {
            OfficeFormat::Docx => $this->paragraphs($document, 'word/document.xml', $text),
            OfficeFormat::Xlsx => $this->workbook($document, $text),
            OfficeFormat::Pptx => $this->slides($document, $text),
            default => throw new \RuntimeException('Not an Office Open XML document.'),
        };

        return $text->result();
    }

    // WordprocessingML and DrawingML share the local names read here: t, tab, br, p, tc, tr
    private function paragraphs(ZipDocument $document, string $entry, ExtractedText $text): void
    {
        $inCell = 0;
        foreach ($document->nodes($entry) as $node) {
            $name = $node->localName;
            if (\XMLReader::ELEMENT === $node->nodeType) {
                if ('t' === $name) {
                    $text->add($inCell > 0 ? ExtractedText::cell($node->readString()) : $node->readString());
                } elseif ('tab' === $name) {
                    $text->add($inCell > 0 ? ' ' : "\t");
                } elseif ('br' === $name || 'cr' === $name) {
                    $text->add($inCell > 0 ? ' ' : "\n");
                } elseif ('tc' === $name) {
                    $node->isEmptyElement ? $text->add("\t") : ++$inCell;
                }
            } elseif (\XMLReader::END_ELEMENT === $node->nodeType) {
                if ('p' === $name) {
                    $text->add($inCell > 0 ? ' ' : "\n");
                } elseif ('tc' === $name) {
                    $inCell = max(0, $inCell - 1);
                    $text->add("\t");
                } elseif ('tr' === $name) {
                    $text->add("\n");
                }
            }
            if ($text->isFull()) {
                return;
            }
        }
    }

    private function slides(ZipDocument $document, ExtractedText $text): void
    {
        $slides = [];
        foreach ($document->entries() as $entry) {
            if (1 === preg_match('#^ppt/slides/slide(\d+)\.xml$#', $entry, $match)) {
                $slides[(int) $match[1]] = $entry;
            }
        }
        ksort($slides);

        foreach ($slides as $number => $entry) {
            $text->add(\sprintf("\n\nSlide %d\n", $number));
            $this->paragraphs($document, $entry, $text);
            if ($text->isFull()) {
                return;
            }
        }
    }

    private function workbook(ZipDocument $document, ExtractedText $text): void
    {
        $sheets = $this->sheets($document);
        if ([] === $sheets) {
            return;
        }

        $strings = $this->sharedStrings($document);
        foreach ($sheets as $name => $entry) {
            $text->add(\sprintf("\n\nSheet: %s\n", ExtractedText::cell($name)));
            $this->sheet($document, $entry, $strings, $text);
            if ($text->isFull()) {
                return;
            }
        }
    }

    /**
     * @return array<string, string> sheet name → archive entry, in workbook order
     */
    private function sheets(ZipDocument $document): array
    {
        // only parts of this archive: a relationship that points outside it is never followed
        $targets = [];
        foreach ($document->nodes('xl/_rels/workbook.xml.rels') as $node) {
            if (\XMLReader::ELEMENT !== $node->nodeType || 'Relationship' !== $node->localName || 'External' === $node->getAttribute('TargetMode')) {
                continue;
            }
            $target = (string) $node->getAttribute('Target');
            $entry = str_starts_with($target, '/') ? substr($target, 1) : 'xl/'.$target;
            if (!str_contains($entry, '..') && $document->has($entry)) {
                $targets[(string) $node->getAttribute('Id')] = $entry;
            }
        }

        $sheets = [];
        foreach ($document->nodes('xl/workbook.xml') as $node) {
            if (\XMLReader::ELEMENT !== $node->nodeType || 'sheet' !== $node->localName) {
                continue;
            }
            $id = $node->getAttributeNs('id', self::RELATIONSHIPS) ?? $node->getAttribute('r:id');
            if (isset($targets[$id])) {
                $sheets[(string) $node->getAttribute('name')] = $targets[$id];
            }
        }

        return $sheets;
    }

    /**
     * @return list<string>
     */
    private function sharedStrings(ZipDocument $document): array
    {
        $strings = [];
        $bytes = 0;
        $current = -1;
        foreach ($document->nodes('xl/sharedStrings.xml') as $node) {
            if (\XMLReader::ELEMENT !== $node->nodeType) {
                continue;
            }
            if ('si' === $node->localName) {
                $strings[++$current] = '';
            } elseif ('t' === $node->localName && $current >= 0) {
                $value = $node->readString();
                $bytes += \strlen($value);
                // a cell that names a string past the cap reads as empty
                if ($bytes > self::MAX_SHARED_STRING_BYTES) {
                    break;
                }
                $strings[$current] .= $value;
            }
        }

        return $strings;
    }

    /**
     * @param list<string> $strings
     */
    private function sheet(ZipDocument $document, string $entry, array $strings, ExtractedText $text): void
    {
        $row = [];
        $column = -1;
        $type = '';
        foreach ($document->nodes($entry) as $node) {
            if (\XMLReader::ELEMENT !== $node->nodeType) {
                continue;
            }

            switch ($node->localName) {
                case 'row':
                    $text->addRow($row);
                    $row = [];
                    $column = -1;
                    break;
                case 'c':
                    $column = $this->column((string) $node->getAttribute('r'), $column + 1);
                    $type = (string) $node->getAttribute('t');
                    break;
                case 'v':
                    $value = $node->readString();
                    $row[$column] = ExtractedText::cell(match ($type) {
                        's' => $strings[(int) $value] ?? '',
                        'b' => '1' === $value ? 'TRUE' : 'FALSE',
                        default => $value,
                    });
                    break;
                case 't':
                    if ('inlineStr' === $type) {
                        $row[$column] = ExtractedText::cell(($row[$column] ?? '').$node->readString());
                    }
                    break;
            }
            if ($text->isFull()) {
                return;
            }
        }
        $text->addRow($row);
    }

    // "BC12" → 54; a cell without a reference follows the previous one
    private function column(string $reference, int $next): int
    {
        if (1 !== preg_match('/^[A-Z]{1,3}/', $reference, $match)) {
            return min($next, self::MAX_COLUMN);
        }

        $index = 0;
        foreach (str_split($match[0]) as $letter) {
            $index = $index * 26 + \ord($letter) - 64;
        }

        return min($index - 1, self::MAX_COLUMN);
    }
}

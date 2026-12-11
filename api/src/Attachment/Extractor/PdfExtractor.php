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

use Smalot\PdfParser\Parser;

/**
 * The text layer of a PDF. A scanned document has none: the result is empty and the caller says so to
 * the model instead of pretending the file was read.
 */
final readonly class PdfExtractor implements TextExtractorInterface
{
    public function supports(string $mime): bool
    {
        return 'application/pdf' === $mime;
    }

    public function extract(string $path, int $maxChars): array
    {
        $text = trim((string) preg_replace("/[ \t]+\n/", "\n", (new Parser())->parseFile($path)->getText()));

        return mb_strlen($text) > $maxChars ? [mb_substr($text, 0, $maxChars), true] : [$text, false];
    }
}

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

final readonly class PlainTextExtractor implements TextExtractorInterface
{
    public function supports(string $mime): bool
    {
        return 'text/plain' === $mime;
    }

    public function extract(string $path, int $maxChars): array
    {
        $text = (string) file_get_contents($path);
        $text = str_starts_with($text, "\xEF\xBB\xBF") ? substr($text, 3) : $text;
        if (!mb_check_encoding($text, 'UTF-8')) {
            // an export from a spreadsheet or an old editor; Windows-1252 reads ISO-8859-1 too
            $text = mb_convert_encoding($text, 'UTF-8', 'Windows-1252');
        }
        $text = trim($text);

        return mb_strlen($text) > $maxChars ? [mb_substr($text, 0, $maxChars), true] : [$text, false];
    }
}

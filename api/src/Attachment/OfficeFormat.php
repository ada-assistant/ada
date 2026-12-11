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

namespace App\Attachment;

/**
 * The office documents an upload may be, each under its canonical type. All are zip archives, which
 * finfo names differently from one libmagic to the next: the format is read from what the archive holds.
 */
enum OfficeFormat: string
{
    case Docx = 'application/vnd.openxmlformats-officedocument.wordprocessingml.document';
    case Xlsx = 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet';
    case Pptx = 'application/vnd.openxmlformats-officedocument.presentationml.presentation';
    case Odt = 'application/vnd.oasis.opendocument.text';
    case Ods = 'application/vnd.oasis.opendocument.spreadsheet';

    private const array MAIN_PARTS = [
        'word/document.xml' => self::Docx,
        'xl/workbook.xml' => self::Xlsx,
        'ppt/presentation.xml' => self::Pptx,
    ];

    public function extension(): string
    {
        return strtolower($this->name);
    }

    public static function detect(string $path): ?self
    {
        if ("PK\x03\x04" !== @file_get_contents($path, false, null, 0, 4)) {
            return null;
        }

        $zip = new \ZipArchive();
        if (true !== $zip->open($path, \ZipArchive::RDONLY)) {
            return null;
        }

        try {
            return self::inArchive($zip);
        } finally {
            $zip->close();
        }
    }

    public static function inArchive(\ZipArchive $zip): ?self
    {
        // an OpenDocument archive states its type in a `mimetype` entry of a few dozen bytes
        $stat = $zip->statName('mimetype');
        if (false !== $stat && $stat['size'] <= 100) {
            return self::tryFrom(trim((string) $zip->getFromName('mimetype', 100)));
        }

        if (false === $zip->locateName('[Content_Types].xml')) {
            return null;
        }
        foreach (self::MAIN_PARTS as $part => $format) {
            if (false !== $zip->locateName($part)) {
                return $format;
            }
        }

        return null;
    }
}

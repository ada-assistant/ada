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

namespace App\Tests\Attachment;

use Symfony\Component\HttpFoundation\File\UploadedFile;

/**
 * Real bytes for the upload tests: a one-pixel PNG, a one-page PDF written with its cross-reference table,
 * and office documents reduced to the parts a reader needs.
 */
final class AttachmentFixture
{
    public const string PNG_BASE64 = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR4nGNgYGD4DwABBAEAfbLI3wAAAABJRU5ErkJggg==';

    public static function png(): string
    {
        return (string) base64_decode(self::PNG_BASE64);
    }

    public static function pdf(string $text): string
    {
        $stream = \sprintf('BT /F1 18 Tf 20 100 Td (%s) Tj ET', addcslashes($text, '()\\'));
        $objects = [
            '<< /Type /Catalog /Pages 2 0 R >>',
            '<< /Type /Pages /Kids [3 0 R] /Count 1 >>',
            '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 300 200] /Contents 4 0 R /Resources << /Font << /F1 5 0 R >> >> >>',
            \sprintf("<< /Length %d >>\nstream\n%s\nendstream", \strlen($stream), $stream),
            '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>',
        ];

        $pdf = "%PDF-1.4\n";
        $offsets = [];
        foreach ($objects as $i => $object) {
            $offsets[] = \strlen($pdf);
            $pdf .= \sprintf("%d 0 obj\n%s\nendobj\n", $i + 1, $object);
        }
        $xref = \strlen($pdf);
        $pdf .= \sprintf("xref\n0 %d\n0000000000 65535 f \n", \count($objects) + 1);
        foreach ($offsets as $offset) {
            $pdf .= \sprintf("%010d 00000 n \n", $offset);
        }

        return $pdf.\sprintf("trailer\n<< /Size %d /Root 1 0 R >>\nstartxref\n%d\n%%%%EOF\n", \count($objects) + 1, $xref);
    }

    /**
     * @param array<string, string> $entries archive entry → content
     */
    public static function zip(array $entries): string
    {
        $path = tempnam(sys_get_temp_dir(), 'ada-zip-');
        \assert(false !== $path);
        $zip = new \ZipArchive();
        $zip->open($path, \ZipArchive::OVERWRITE);
        foreach ($entries as $name => $content) {
            $zip->addFromString($name, $content);
        }
        $zip->close();
        $bytes = (string) file_get_contents($path);
        unlink($path);

        return $bytes;
    }

    /**
     * @param list<string> $paragraphs
     */
    public static function docx(array $paragraphs, string $extraXml = ''): string
    {
        $body = implode('', array_map(static fn (string $text): string => '<w:p><w:r><w:t xml:space="preserve">'.self::xml($text).'</w:t></w:r></w:p>', $paragraphs));

        return self::zip([
            '[Content_Types].xml' => self::CONTENT_TYPES,
            'word/document.xml' => '<?xml version="1.0" encoding="UTF-8"?><w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"><w:body>'.$body.$extraXml.'</w:body></w:document>',
        ]);
    }

    /**
     * @param array<string, list<list<string|int|float|null>>> $sheets sheet name → rows; a null leaves the cell out
     */
    public static function xlsx(array $sheets): string
    {
        $entries = ['[Content_Types].xml' => self::CONTENT_TYPES];
        $strings = [];
        $workbook = '';
        $relationships = '';
        $index = 0;
        foreach ($sheets as $name => $rows) {
            ++$index;
            $data = '';
            foreach ($rows as $r => $cells) {
                $data .= \sprintf('<row r="%d">', $r + 1);
                foreach ($cells as $c => $value) {
                    if (null === $value) {
                        continue;
                    }
                    $reference = \chr(65 + $c).($r + 1);
                    if (\is_string($value)) {
                        $strings[] = $value;
                        $data .= \sprintf('<c r="%s" t="s"><v>%d</v></c>', $reference, \count($strings) - 1);
                    } else {
                        $data .= \sprintf('<c r="%s"><v>%s</v></c>', $reference, $value);
                    }
                }
                $data .= '</row>';
            }
            $entries[\sprintf('xl/worksheets/sheet%d.xml', $index)] = '<?xml version="1.0" encoding="UTF-8"?><worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetData>'.$data.'</sheetData></worksheet>';
            $workbook .= \sprintf('<sheet name="%s" sheetId="%d" r:id="rId%d"/>', self::xml($name), $index, $index);
            $relationships .= \sprintf('<Relationship Id="rId%d" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet%d.xml"/>', $index, $index);
        }
        $entries['xl/workbook.xml'] = '<?xml version="1.0" encoding="UTF-8"?><workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><sheets>'.$workbook.'</sheets></workbook>';
        $entries['xl/_rels/workbook.xml.rels'] = '<?xml version="1.0" encoding="UTF-8"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'.$relationships.'</Relationships>';
        $entries['xl/sharedStrings.xml'] = '<?xml version="1.0" encoding="UTF-8"?><sst xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'.implode('', array_map(static fn (string $text): string => '<si><t>'.self::xml($text).'</t></si>', $strings)).'</sst>';

        return self::zip($entries);
    }

    /**
     * @param list<string> $slides one line of text per slide
     */
    public static function pptx(array $slides): string
    {
        $entries = ['[Content_Types].xml' => self::CONTENT_TYPES, 'ppt/presentation.xml' => '<?xml version="1.0" encoding="UTF-8"?><p:presentation xmlns:p="http://schemas.openxmlformats.org/presentationml/2006/main"/>'];
        foreach ($slides as $i => $text) {
            $entries[\sprintf('ppt/slides/slide%d.xml', $i + 1)] = '<?xml version="1.0" encoding="UTF-8"?><p:sld xmlns:p="http://schemas.openxmlformats.org/presentationml/2006/main" xmlns:a="http://schemas.openxmlformats.org/drawingml/2006/main"><p:cSld><p:spTree><p:sp><p:txBody><a:p><a:r><a:t>'.self::xml($text).'</a:t></a:r></a:p></p:txBody></p:sp></p:spTree></p:cSld></p:sld>';
        }

        return self::zip($entries);
    }

    /**
     * @param list<string> $paragraphs
     */
    public static function odt(array $paragraphs): string
    {
        $body = implode('', array_map(static fn (string $text): string => '<text:p>'.self::xml($text).'</text:p>', $paragraphs));

        return self::openDocument('application/vnd.oasis.opendocument.text', '<office:text>'.$body.'</office:text>');
    }

    /**
     * @param array<string, list<list<string>>> $sheets sheet name → rows
     */
    public static function ods(array $sheets): string
    {
        $body = '';
        foreach ($sheets as $name => $rows) {
            $body .= \sprintf('<table:table table:name="%s">', self::xml($name));
            foreach ($rows as $cells) {
                $body .= '<table:table-row>';
                foreach ($cells as $cell) {
                    $body .= '' === $cell ? '<table:table-cell/>' : '<table:table-cell><text:p>'.self::xml($cell).'</text:p></table:table-cell>';
                }
                $body .= '<table:table-cell table:number-columns-repeated="16000"/></table:table-row>';
            }
            $body .= '</table:table>';
        }

        return self::openDocument('application/vnd.oasis.opendocument.spreadsheet', '<office:spreadsheet>'.$body.'</office:spreadsheet>');
    }

    private const string CONTENT_TYPES = '<?xml version="1.0" encoding="UTF-8"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Default Extension="xml" ContentType="application/xml"/></Types>';

    private static function openDocument(string $mime, string $body): string
    {
        return self::zip([
            'mimetype' => $mime,
            'content.xml' => '<?xml version="1.0" encoding="UTF-8"?><office:document-content xmlns:office="urn:oasis:names:tc:opendocument:xmlns:office:1.0" xmlns:text="urn:oasis:names:tc:opendocument:xmlns:text:1.0" xmlns:table="urn:oasis:names:tc:opendocument:xmlns:table:1.0"><office:body>'.$body.'</office:body></office:document-content>',
        ]);
    }

    private static function xml(string $text): string
    {
        return htmlspecialchars($text, \ENT_XML1 | \ENT_QUOTES);
    }

    public static function upload(string $name, string $bytes): UploadedFile
    {
        $path = tempnam(sys_get_temp_dir(), 'ada-upload-');
        \assert(false !== $path);
        file_put_contents($path, $bytes);

        return new UploadedFile($path, $name, null, null, true);
    }
}

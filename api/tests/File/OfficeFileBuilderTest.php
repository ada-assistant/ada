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

namespace App\Tests\File;

use App\Attachment\Extractor\OfficeOpenXmlExtractor;
use App\Attachment\Extractor\PdfExtractor;
use App\Attachment\OfficeFormat;
use App\File\GeneratedFileBuilder;
use App\File\OfficeFileBuilder;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

final class OfficeFileBuilderTest extends TestCase
{
    private const string MARKDOWN = <<<'MD'
        # Rapport d'été

        Un paragraphe avec du **gras**, un [lien](https://example.com) et R&D <b>brut</b>.
        Suite de la ligne.

        - premier
        - second

        | Poste | Coût |
        |---|---|
        | Loyer | 950 |

        ```php
        echo 1;
        echo 2;
        ```
        MD;

    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir().'/ada_office_'.uniqid();
    }

    protected function tearDown(): void
    {
        new Filesystem()->remove($this->dir);
    }

    private function builder(): OfficeFileBuilder
    {
        return new OfficeFileBuilder(new GeneratedFileBuilder(), $this->dir);
    }

    private function path(string $bytes): string
    {
        $path = $this->dir.'/'.uniqid('out');
        new Filesystem()->dumpFile($path, $bytes);

        return $path;
    }

    public function testAPdfCarriesTheTextOfItsMarkdown(): void
    {
        $file = $this->builder()->pdf('../rapport.md', self::MARKDOWN);

        self::assertSame('rapport.pdf', $file['filename']);
        self::assertSame('application/pdf', $file['mime']);
        self::assertStringStartsWith('%PDF-', $file['bytes']);
        [$text] = (new PdfExtractor())->extract($this->path($file['bytes']), 5000);
        self::assertStringContainsString("Rapport d'été", $text);
        self::assertStringContainsString('R&D <b>brut</b>', $text);
        self::assertStringContainsString('Loyer', $text);
        self::assertStringContainsString('echo 2;', $text);
    }

    public function testAWordDocumentIsReadBackByTheAttachmentExtractor(): void
    {
        $file = $this->builder()->docx('rapport', self::MARKDOWN);
        $path = $this->path($file['bytes']);

        self::assertSame('rapport.docx', $file['filename']);
        self::assertSame(OfficeFormat::Docx->value, $file['mime']);
        self::assertSame(OfficeFormat::Docx, OfficeFormat::detect($path));
        [$text] = (new OfficeOpenXmlExtractor())->extract($path, 5000);
        self::assertStringContainsString("Rapport d'été", $text);
        self::assertStringContainsString('Un paragraphe avec du gras, un lien et R&D <b>brut</b>. Suite de la ligne.', $text);
        self::assertStringContainsString("premier\nsecond", $text);
        self::assertStringContainsString("Poste\tCoût\nLoyer\t950", $text);
        self::assertStringContainsString("echo 1;\necho 2;", $text);
    }

    public function testAnImageIsNeverLoadedOnlyItsCaptionIsKept(): void
    {
        $secret = $this->path('TOP SECRET');
        $markdown = \sprintf("# Doc\n\n![local caption](%s)\n\n![remote caption](http://127.0.0.1:9/x.png)\n\n<img src=\"file://%s\">", $secret, $secret);

        $docx = $this->builder()->docx('a', $markdown);
        $pdf = $this->builder()->pdf('a', $markdown);

        $zip = new \ZipArchive();
        $zip->open($this->path($docx['bytes']));
        for ($i = 0; $i < $zip->numFiles; ++$i) {
            self::assertStringNotContainsString('media/', (string) $zip->getNameIndex($i));
        }
        [$text] = (new OfficeOpenXmlExtractor())->extract($this->path($docx['bytes']), 5000);
        self::assertStringContainsString('local caption', $text);
        self::assertStringNotContainsString('TOP SECRET', $text);
        [$text] = (new PdfExtractor())->extract($this->path($pdf['bytes']), 5000);
        self::assertStringContainsString('remote caption', $text);
        self::assertStringNotContainsString('TOP SECRET', $text);
    }

    public function testAWorkbookIsReadBackSheetBySheet(): void
    {
        $file = $this->builder()->xlsx('budget.csv', [
            [['Poste', 'Coût', 'Payé'], ['Loyer', 950, true], ['Café', 12.5, null]],
            [['Note'], ['00123']],
            [['x']],
        ], ['Budget: 2026/27', 'Budget: 2026/27']);
        $path = $this->path($file['bytes']);

        self::assertSame('budget.xlsx', $file['filename']);
        self::assertSame(OfficeFormat::Xlsx->value, $file['mime']);
        [$text] = (new OfficeOpenXmlExtractor())->extract($path, 5000);
        self::assertSame("Sheet: Budget 2026 27\nPoste\tCoût\tPayé\nLoyer\t950\tTRUE\nCafé\t12.5\n\nSheet: Budget 2026 27 2\nNote\n00123\n\nSheet: Sheet3\nx", $text);
    }

    public function testACellIsNeverWrittenAsAFormula(): void
    {
        $file = $this->builder()->xlsx('a', [[['=1+1', '+33 6', '-5', '@cmd', -5]]], ['S']);
        $path = $this->path($file['bytes']);

        $zip = new \ZipArchive();
        $zip->open($path);
        self::assertStringNotContainsString('<f>', (string) $zip->getFromName('xl/worksheets/sheet1.xml'));
        [$text] = (new OfficeOpenXmlExtractor())->extract($path, 5000);
        self::assertSame("Sheet: S\n'=1+1\t'+33 6\t-5\t'@cmd\t-5", $text);
    }

    public function testWhatCannotBeBuiltIsRefused(): void
    {
        $refused = static function (callable $build, string $message): void {
            try {
                $build();
                self::fail('refused');
            } catch (\InvalidArgumentException $e) {
                self::assertStringContainsString($message, $e->getMessage());
            }
        };

        $refused(fn () => $this->builder()->pdf('a.pdf', "  \n"), 'empty');
        $refused(fn () => $this->builder()->docx('a.docx', str_repeat('a', OfficeFileBuilder::MAX_MARKDOWN_CHARS + 1)), 'split the document');
        $refused(fn () => $this->builder()->xlsx('a.xlsx', []), '"sheets"');
        $refused(fn () => $this->builder()->xlsx('a.xlsx', [[]]), 'at least one row');
        $refused(fn () => $this->builder()->xlsx('a.xlsx', [['flat']]), 'list of cells');
        $refused(fn () => $this->builder()->xlsx('a.xlsx', [[[['nested']]]]), 'not a string');
        self::assertSame([], glob($this->dir.'/tmp/*'));
    }
}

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

namespace App\Tests\Attachment\Extractor;

use App\Attachment\AttachmentTextExtractor;
use App\Attachment\Extractor\OfficeOpenXmlExtractor;
use App\Attachment\Extractor\OpenDocumentExtractor;
use App\Attachment\Extractor\PdfExtractor;
use App\Attachment\Extractor\PlainTextExtractor;
use App\Tests\Attachment\AttachmentFixture;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

final class ExtractorsTest extends TestCase
{
    private function file(string $bytes): string
    {
        return AttachmentFixture::upload('x', $bytes)->getPathname();
    }

    public function testThePdfExtractorReadsTheTextLayer(): void
    {
        [$text, $truncated] = (new PdfExtractor())->extract($this->file(AttachmentFixture::pdf('Quarterly report (draft)')), 1000);

        self::assertSame('Quarterly report (draft)', $text);
        self::assertFalse($truncated);
    }

    public function testThePdfExtractorCutsAtTheLimit(): void
    {
        [$text, $truncated] = (new PdfExtractor())->extract($this->file(AttachmentFixture::pdf('abcdefghij')), 4);

        self::assertSame('abcd', $text);
        self::assertTrue($truncated);
    }

    public function testThePdfExtractorFailsOnABrokenFile(): void
    {
        $this->expectException(\Throwable::class);

        (new PdfExtractor())->extract($this->file('not a pdf'), 1000);
    }

    public function testThePlainTextExtractorStripsTheBomAndKeepsUtf8(): void
    {
        [$text, $truncated] = (new PlainTextExtractor())->extract($this->file("\xEF\xBB\xBFcafé\n"), 1000);

        self::assertSame('café', $text);
        self::assertFalse($truncated);
    }

    public function testThePlainTextExtractorReadsALegacyEncoding(): void
    {
        [$text] = (new PlainTextExtractor())->extract($this->file("caf\xE9 cr\xE8me"), 1000);

        self::assertSame('café crème', $text);
    }

    public function testThePlainTextExtractorCutsOnCharactersNotBytes(): void
    {
        [$text, $truncated] = (new PlainTextExtractor())->extract($this->file('ééééé'), 3);

        self::assertSame('ééé', $text);
        self::assertTrue($truncated);
    }

    public function testEachExtractorClaimsOnlyItsType(): void
    {
        self::assertTrue((new PdfExtractor())->supports('application/pdf'));
        self::assertFalse((new PdfExtractor())->supports('text/plain'));
        self::assertTrue((new PlainTextExtractor())->supports('text/plain'));
        self::assertFalse((new PlainTextExtractor())->supports('application/pdf'));
        self::assertTrue((new OfficeOpenXmlExtractor())->supports('application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'));
        self::assertFalse((new OfficeOpenXmlExtractor())->supports('application/vnd.oasis.opendocument.text'));
        self::assertTrue((new OpenDocumentExtractor())->supports('application/vnd.oasis.opendocument.text'));
        self::assertFalse((new OpenDocumentExtractor())->supports('application/zip'));
    }

    public function testAWordDocumentIsReadParagraphByParagraph(): void
    {
        $table = '<w:tbl><w:tr><w:tc><w:p><w:r><w:t>Name</w:t></w:r></w:p></w:tc><w:tc><w:p><w:r><w:t>Qty</w:t></w:r></w:p></w:tc></w:tr></w:tbl>';

        [$text, $truncated] = (new OfficeOpenXmlExtractor())->extract($this->file(AttachmentFixture::docx(['Rapport d’été', 'Second <paragraph>'], $table)), 1000);

        self::assertSame("Rapport d’été\nSecond <paragraph>\nName\tQty", $text);
        self::assertFalse($truncated);
    }

    public function testAWorkbookIsOneTablePerSheetWithoutItsEmptyRows(): void
    {
        $xlsx = AttachmentFixture::xlsx([
            'Budget' => [['Item', 'Cost'], [], ['Rent', 950], [null, 12.5]],
            'Notes' => [['Call the bank']],
        ]);

        [$text] = (new OfficeOpenXmlExtractor())->extract($this->file($xlsx), 1000);

        self::assertSame("Sheet: Budget\nItem\tCost\nRent\t950\n\t12.5\n\nSheet: Notes\nCall the bank", $text);
    }

    public function testAPresentationIsReadSlideBySlide(): void
    {
        [$text] = (new OfficeOpenXmlExtractor())->extract($this->file(AttachmentFixture::pptx(['Roadmap', 'Questions?'])), 1000);

        self::assertSame("Slide 1\nRoadmap\n\nSlide 2\nQuestions?", $text);
    }

    public function testAnOpenDocumentTextIsRead(): void
    {
        [$text] = (new OpenDocumentExtractor())->extract($this->file(AttachmentFixture::odt(['Première ligne', 'Deuxième ligne'])), 1000);

        self::assertSame("Première ligne\nDeuxième ligne", $text);
    }

    public function testAnOpenDocumentSpreadsheetDropsItsPaddingCells(): void
    {
        [$text] = (new OpenDocumentExtractor())->extract($this->file(AttachmentFixture::ods(['Stock' => [['Ref', 'Left'], ['', ''], ['A-1', '4']]])), 1000);

        self::assertSame("Sheet: Stock\nRef\tLeft\nA-1\t4", $text);
    }

    public function testAnOfficeDocumentIsCutAtTheLimit(): void
    {
        [$text, $truncated] = (new OfficeOpenXmlExtractor())->extract($this->file(AttachmentFixture::docx(array_fill(0, 500, 'éééééééééé'))), 25);

        self::assertSame(25, mb_strlen((string) $text));
        self::assertTrue($truncated);
    }

    public function testAnArchiveWithTooManyEntriesIsNotRead(): void
    {
        $entries = ['[Content_Types].xml' => '<Types/>', 'word/document.xml' => '<w:document xmlns:w="urn:w"><w:t>secret</w:t></w:document>'];
        for ($i = 0; $i < 2001; ++$i) {
            $entries['junk/'.$i] = 'x';
        }

        $this->expectExceptionMessage('too many entries');

        (new OfficeOpenXmlExtractor())->extract($this->file(AttachmentFixture::zip($entries)), 1000);
    }

    public function testAnArchiveThatExpandsTooMuchIsNotRead(): void
    {
        $bomb = AttachmentFixture::zip([
            '[Content_Types].xml' => '<Types/>',
            'word/document.xml' => '<w:document xmlns:w="urn:w"><w:t>'.str_repeat('a', 4 * 1024 * 1024).'</w:t></w:document>',
        ]);

        $this->expectExceptionMessage('expands to more');

        (new OfficeOpenXmlExtractor())->extract($this->file($bomb), 1000);
    }

    public function testADocumentThatDeclaresAnEntityIsNotRead(): void
    {
        $secret = $this->file('TOP SECRET');
        $xml = \sprintf('<?xml version="1.0"?><!DOCTYPE d [<!ENTITY x SYSTEM "file://%s">]><w:document xmlns:w="urn:w"><w:p><w:r><w:t>before &x; after</w:t></w:r></w:p></w:document>', $secret);
        $docx = $this->file(AttachmentFixture::zip(['[Content_Types].xml' => '<Types/>', 'word/document.xml' => $xml]));

        [$text] = (new AttachmentTextExtractor([new OfficeOpenXmlExtractor()], new NullLogger()))->extract($docx, 'application/vnd.openxmlformats-officedocument.wordprocessingml.document', 1000);

        self::assertNull($text);
    }

    public function testATruncatedOfficeFileHasNoText(): void
    {
        $docx = AttachmentFixture::docx(['Hello']);
        $extractor = new AttachmentTextExtractor([new OfficeOpenXmlExtractor(), new OpenDocumentExtractor()], new NullLogger());

        self::assertSame([null, false], $extractor->extract($this->file(substr($docx, 0, (int) (\strlen($docx) / 2))), 'application/vnd.openxmlformats-officedocument.wordprocessingml.document', 1000));
        self::assertSame([null, false], $extractor->extract($this->file($docx), 'application/vnd.oasis.opendocument.text', 1000));
    }

    public function testASheetThatLivesOutsideTheArchiveIsNotFollowed(): void
    {
        $xlsx = AttachmentFixture::zip([
            '[Content_Types].xml' => '<Types/>',
            'xl/workbook.xml' => '<workbook xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><sheets><sheet name="Remote" r:id="rId1"/></sheets></workbook>',
            'xl/_rels/workbook.xml.rels' => '<Relationships><Relationship Id="rId1" Target="https://example.com/sheet.xml" TargetMode="External"/></Relationships>',
        ]);

        [$text] = (new OfficeOpenXmlExtractor())->extract($this->file($xlsx), 1000);

        self::assertSame('', $text);
    }
}

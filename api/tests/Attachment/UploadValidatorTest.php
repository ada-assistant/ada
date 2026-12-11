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

use App\Attachment\AttachmentException;
use App\Attachment\AttachmentTextExtractor;
use App\Attachment\Extractor\OfficeOpenXmlExtractor;
use App\Attachment\Extractor\OpenDocumentExtractor;
use App\Attachment\Extractor\PdfExtractor;
use App\Attachment\Extractor\PlainTextExtractor;
use App\Attachment\UploadValidator;
use App\Enum\AttachmentKind;
use App\File\FilenameCleaner;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\HttpFoundation\File\UploadedFile;

final class UploadValidatorTest extends TestCase
{
    /**
     * @param array<string, string> $ini PHP settings seen by the validator; the generous defaults leave Ada's limits alone
     */
    private function validator(int $maxFileMb = 10, int $maxPerMessage = 5, int $maxTotalMb = 30, int $maxTextChars = 24000, array $ini = ['upload_max_filesize' => '12M', 'post_max_size' => '40M']): UploadValidator
    {
        $extractor = new AttachmentTextExtractor([new PlainTextExtractor(), new PdfExtractor(), new OfficeOpenXmlExtractor(), new OpenDocumentExtractor()], new NullLogger());

        return new UploadValidator($extractor, new FilenameCleaner(), $maxFileMb, $maxPerMessage, $maxTotalMb, $maxTextChars, null, static fn (string $name): string => $ini[$name] ?? '');
    }

    private function refused(UploadedFile $file, string $key, bool $vision = true, ?UploadValidator $validator = null): void
    {
        try {
            ($validator ?? $this->validator())->prepare([$file], $vision);
            self::fail('The upload should have been refused.');
        } catch (AttachmentException $e) {
            self::assertSame($key, $e->messageKey);
        }
    }

    public function testAPngIsAnImageForAModelThatSees(): void
    {
        [$image] = $this->validator()->prepare([AttachmentFixture::upload('../photo.png', AttachmentFixture::png())], true);

        self::assertSame(AttachmentKind::Image, $image->kind);
        self::assertSame('image/png', $image->mime);
        self::assertSame('photo.png', $image->filename);
        self::assertNull($image->text);
    }

    public function testAnImageIsRefusedForAModelThatCannotSee(): void
    {
        $this->refused(AttachmentFixture::upload('photo.png', AttachmentFixture::png()), 'attachment.error.no_vision', vision: false);
    }

    public function testTheTypeComesFromTheBytesNotFromTheName(): void
    {
        // a PNG named .txt is still an image, a text named .png is still text
        [$image, $text] = $this->validator()->prepare([AttachmentFixture::upload('notes.txt', AttachmentFixture::png()), AttachmentFixture::upload('fake.png', 'just text')], true);

        self::assertSame(AttachmentKind::Image, $image->kind);
        self::assertSame('image/png', $image->mime);
        self::assertSame(AttachmentKind::Document, $text->kind);
        self::assertSame('just text', $text->text);
    }

    public function testAnSvgIsNotAnImage(): void
    {
        $this->refused(AttachmentFixture::upload('logo.svg', '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>'), 'attachment.error.unsupported');
    }

    public function testAPdfIsADocumentWithItsText(): void
    {
        [$pdf] = $this->validator()->prepare([AttachmentFixture::upload('report.pdf', AttachmentFixture::pdf('Hello PDF'))], false);

        self::assertSame(AttachmentKind::Document, $pdf->kind);
        self::assertSame('application/pdf', $pdf->mime);
        self::assertSame('Hello PDF', $pdf->text);
    }

    public function testAPdfWithoutATextLayerIsKeptWithoutText(): void
    {
        [$pdf] = $this->validator()->prepare([AttachmentFixture::upload('scan.pdf', AttachmentFixture::pdf(''))], false);

        self::assertSame(AttachmentKind::Document, $pdf->kind);
        self::assertNull($pdf->text);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function sources(): iterable
    {
        yield 'csv' => ['table.csv', "a,b\n1,2\n"];
        yield 'markdown' => ['README.md', "# Title\n"];
        yield 'php' => ['Foo.php', "<?php\necho 1;\n"];
        yield 'typescript, which finfo takes for a video' => ['main.ts', "export const a: number = 1\n"];
        yield 'json' => ['data.json', '{"a":1}'];
        yield 'shell' => ['run.sh', "#!/bin/sh\necho hi\n"];
    }

    #[DataProvider('sources')]
    public function testTextAndCodeAreDocuments(string $name, string $content): void
    {
        [$file] = $this->validator()->prepare([AttachmentFixture::upload($name, $content)], false);

        self::assertSame(AttachmentKind::Document, $file->kind);
        self::assertSame('text/plain', $file->mime);
        self::assertSame(trim($content), $file->text);
    }

    public function testABinaryIsRefusedWhateverItsExtension(): void
    {
        $this->refused(AttachmentFixture::upload('tool.txt', "MZ\x90\0\x03\0\0\0binary"), 'attachment.error.unsupported');
        $this->refused(AttachmentFixture::upload('archive.zip', "PK\x03\x04\0\0\0\0"), 'attachment.error.unsupported');
    }

    public function testAnOfficeDocumentIsRecognisedByItsContentNotItsName(): void
    {
        [$docx, $ods] = $this->validator()->prepare([
            AttachmentFixture::upload('notes.txt', AttachmentFixture::docx(['Hello Word'])),
            AttachmentFixture::upload('stock.bin', AttachmentFixture::ods(['Stock' => [['A-1', '4']]])),
        ], false);

        self::assertSame(AttachmentKind::Document, $docx->kind);
        self::assertSame('application/vnd.openxmlformats-officedocument.wordprocessingml.document', $docx->mime);
        self::assertSame('Hello Word', $docx->text);
        self::assertSame('application/vnd.oasis.opendocument.spreadsheet', $ods->mime);
        self::assertSame("Sheet: Stock\nA-1\t4", $ods->text);
    }

    public function testAnArchiveNamedLikeAnOfficeDocumentIsRefused(): void
    {
        $this->refused(AttachmentFixture::upload('report.docx', AttachmentFixture::zip(['readme.txt' => 'hello'])), 'attachment.error.unsupported');
        $this->refused(AttachmentFixture::upload('report.xlsx', AttachmentFixture::zip(['mimetype' => 'application/epub+zip'])), 'attachment.error.unsupported');
    }

    public function testAnOfficeDocumentThatCannotBeReadIsKeptWithoutText(): void
    {
        $entries = ['[Content_Types].xml' => '<Types/>', 'word/document.xml' => '<w:document xmlns:w="urn:w"><w:t>'.str_repeat('a', 4 * 1024 * 1024).'</w:t></w:document>'];

        [$docx] = $this->validator()->prepare([AttachmentFixture::upload('big.docx', AttachmentFixture::zip($entries))], false);

        self::assertSame(AttachmentKind::Document, $docx->kind);
        self::assertNull($docx->text);
    }

    public function testAnEmptyFileIsRefused(): void
    {
        $this->refused(AttachmentFixture::upload('empty.txt', ''), 'attachment.error.empty');
    }

    public function testALongTextIsCutAndSaysSo(): void
    {
        [$file] = $this->validator(maxTextChars: 10)->prepare([AttachmentFixture::upload('big.txt', str_repeat('a', 50))], false);

        self::assertSame(str_repeat('a', 10), $file->text);
        self::assertTrue($file->truncated);
    }

    public function testAFileOverTheSizeLimitIsRefused(): void
    {
        $this->refused(AttachmentFixture::upload('big.txt', str_repeat('a', 1024 * 1024 + 1)), 'attachment.error.too_large', validator: $this->validator(maxFileMb: 1));
    }

    public function testTooManyFilesAreRefused(): void
    {
        $files = [AttachmentFixture::upload('a.txt', 'a'), AttachmentFixture::upload('b.txt', 'b'), AttachmentFixture::upload('c.txt', 'c')];

        $this->expectException(AttachmentException::class);
        $this->expectExceptionMessage('attachment.error.too_many');

        $this->validator(maxPerMessage: 2)->prepare($files, false);
    }

    public function testTheTotalSizeIsBounded(): void
    {
        $files = [
            AttachmentFixture::upload('a.txt', str_repeat('a', 700 * 1024)),
            AttachmentFixture::upload('b.txt', str_repeat('b', 700 * 1024)),
        ];

        $this->expectException(AttachmentException::class);
        $this->expectExceptionMessage('attachment.error.total_too_large');

        $this->validator(maxFileMb: 1, maxTotalMb: 1)->prepare($files, false);
    }

    public function testOneBadFileRefusesTheWholeBatch(): void
    {
        $this->expectException(AttachmentException::class);

        $this->validator()->prepare([AttachmentFixture::upload('ok.txt', 'fine'), AttachmentFixture::upload('bad.zip', "PK\x03\x04\0")], false);
    }

    public function testAnUploadThatFailedInTransitIsRefused(): void
    {
        $file = new UploadedFile(AttachmentFixture::upload('a.txt', 'a')->getPathname(), 'a.txt', null, \UPLOAD_ERR_INI_SIZE, true);

        $this->refused($file, 'attachment.error.too_large');
    }

    public function testItReportsPhpsLimitsWhenTheyAreLowerThanAdas(): void
    {
        $limits = $this->validator(ini: ['upload_max_filesize' => '2M', 'post_max_size' => '8M'])->limits();

        self::assertSame(2 * 1024 * 1024, $limits->maxFileBytes);
        self::assertSame(8 * 1024 * 1024, $limits->maxTotalBytes);
    }

    public function testAnUploadPhpCutNamesTheLimitPhpApplied(): void
    {
        $file = new UploadedFile(AttachmentFixture::upload('a.txt', 'a')->getPathname(), 'a.txt', null, \UPLOAD_ERR_INI_SIZE, true);

        try {
            $this->validator(ini: ['upload_max_filesize' => '2M', 'post_max_size' => '8M'])->prepare([$file], false);
            self::fail('The upload should have been refused.');
        } catch (AttachmentException $e) {
            self::assertSame(['name' => 'a.txt', 'max' => 2], $e->parameters);
        }
    }

    public function testItReportsTheLimitsToTheClient(): void
    {
        $limits = $this->validator(maxFileMb: 2, maxPerMessage: 3, maxTotalMb: 5)->limits();

        self::assertSame(2 * 1024 * 1024, $limits->maxFileBytes);
        self::assertSame(3, $limits->maxFiles);
        self::assertSame(5 * 1024 * 1024, $limits->maxTotalBytes);
    }
}

<?php

declare(strict_types=1);

namespace Ada\Cli\Tests\Agent;

use Ada\Cli\Agent\AttachmentRefusedException;
use Ada\Cli\Agent\Attachments;
use Ada\Cli\Api\Dto\UploadLimits;
use Ada\Cli\Policy\DenyList;
use Ada\Cli\Policy\PathGuard;
use Ada\Cli\Policy\Workspace;
use Ada\Cli\Tests\Tool\WorkspaceFixtureTrait;
use PHPUnit\Framework\TestCase;

final class AttachmentsTest extends TestCase
{
    use WorkspaceFixtureTrait;

    // a one-pixel PNG
    private const string PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR4nGNgYGD4DwABBAEAfbLI3wAAAABJRU5ErkJggg==';

    private function attachments(?UploadLimits $limits = null): Attachments
    {
        $this->createWorkspace();
        $root = realpath($this->root) ?: $this->root;
        $this->root = $root;

        return new Attachments(new PathGuard(Workspace::open($root), new DenyList()), $limits ?? new UploadLimits(1024, 3, 2048));
    }

    public function testAnImageIsTypedFromItsBytesNotItsName(): void
    {
        $files = $this->attachments();
        file_put_contents($this->root.'/shot.txt', base64_decode(self::PNG));

        $attachment = $files->add('shot.txt');

        self::assertTrue($attachment->isImage);
        self::assertSame('image/png', $attachment->mime);
        self::assertSame('shot.txt', $attachment->name);
        self::assertSame($this->root.'/shot.txt', $attachment->path);
    }

    public function testTextAPdfAndOfficeFilesAreAccepted(): void
    {
        $files = $this->attachments();
        file_put_contents($this->root.'/notes.md', "# hi\n");
        file_put_contents($this->root.'/doc.pdf', "%PDF-1.4\n%\xE2\xE3\xCF\xD3\n");
        file_put_contents($this->root.'/report.docx', "PK\x03\x04\0\0\0\0");

        foreach (['notes.md', 'doc.pdf', 'report.docx'] as $name) {
            self::assertFalse($files->add($name)->isImage, $name);
        }
        self::assertSame(3, $files->count());
    }

    public function testASecretStaysOnTheMachineEvenWhenTheHumanAsks(): void
    {
        $files = $this->attachments();
        file_put_contents($this->root.'/.env', 'SECRET=1');
        file_put_contents($this->root.'/key.pem', 'x');

        foreach (['.env', 'key.pem'] as $name) {
            try {
                $files->add($name);
                self::fail($name.' was attached');
            } catch (AttachmentRefusedException $e) {
                self::assertStringContainsString('refused by local policy', $e->getMessage());
            }
        }
        self::assertTrue($files->isEmpty());
    }

    public function testAFileOutsideTheWorkspaceIsRefused(): void
    {
        $files = $this->attachments();
        $outside = tempnam(sys_get_temp_dir(), 'ada-outside-');
        \assert(false !== $outside);
        file_put_contents($outside, 'hi');

        try {
            $this->expectException(AttachmentRefusedException::class);
            $this->expectExceptionMessage('refused by local policy');
            $files->add($outside);
        } finally {
            unlink($outside);
        }
    }

    public function testASymlinkCannotSmuggleAFileOutOfTheRoot(): void
    {
        $files = $this->attachments();
        $outside = tempnam(sys_get_temp_dir(), 'ada-outside-');
        \assert(false !== $outside);
        file_put_contents($outside, 'hi');
        symlink($outside, $this->root.'/link.txt');

        try {
            $this->expectException(AttachmentRefusedException::class);
            $files->add('link.txt');
        } finally {
            unlink($outside);
        }
    }

    public function testMissingEmptyAndDirectoryPathsAreRefused(): void
    {
        $files = $this->attachments();
        touch($this->root.'/empty.txt');
        mkdir($this->root.'/dir');

        foreach (['nope.txt' => 'not a readable file', 'empty.txt' => 'empty', 'dir' => 'not a readable file', '' => 'No file given'] as $path => $reason) {
            try {
                $files->add($path);
                self::fail('"'.$path.'" was attached');
            } catch (AttachmentRefusedException $e) {
                self::assertStringContainsString($reason, $e->getMessage());
            }
        }
    }

    public function testBinaryDataThatIsNotADocumentIsRefused(): void
    {
        $files = $this->attachments();
        file_put_contents($this->root.'/tool.bin', "\x7FELF\0\0\0\0");

        $this->expectException(AttachmentRefusedException::class);
        $this->expectExceptionMessage('not supported');
        $files->add('tool.bin');
    }

    public function testTheLimitsOfTheServerApply(): void
    {
        $files = $this->attachments();
        file_put_contents($this->root.'/big.txt', str_repeat('x', 2000));
        foreach (['a', 'b', 'c', 'd'] as $name) {
            file_put_contents($this->root.'/'.$name.'.txt', str_repeat('x', 900));
        }

        try {
            $files->add('big.txt');
            self::fail('over the size of one file');
        } catch (AttachmentRefusedException $e) {
            self::assertStringContainsString('limit for one file', $e->getMessage());
        }

        $files->add('a.txt');
        $files->add('b.txt');
        try {
            $files->add('c.txt');
            self::fail('over the total');
        } catch (AttachmentRefusedException $e) {
            self::assertStringContainsString('in total', $e->getMessage());
        }
        self::assertSame(2, $files->count());
    }

    public function testNoMoreFilesThanTheServerAccepts(): void
    {
        $files = $this->attachments(new UploadLimits(1024, 2, 4096));
        foreach (['a', 'b', 'c'] as $name) {
            file_put_contents($this->root.'/'.$name.'.txt', $name);
        }
        $files->add('a.txt');
        $files->add('b.txt');

        $this->expectException(AttachmentRefusedException::class);
        $this->expectExceptionMessage('At most 2 files');
        $files->add('c.txt');
    }

    public function testTheSameFileIsAttachedOnce(): void
    {
        $files = $this->attachments();
        file_put_contents($this->root.'/a.txt', 'a');

        $files->add('a.txt');
        $files->add('./a.txt');

        self::assertSame(1, $files->count());
    }

    public function testAPathPastedWithQuotesOrEscapedSpacesIsUnderstood(): void
    {
        $files = $this->attachments();
        file_put_contents($this->root.'/my notes.txt', 'a');
        file_put_contents($this->root.'/other notes.txt', 'b');

        self::assertSame('my notes.txt', $files->add("'my notes.txt'")->name);
        self::assertSame('other notes.txt', $files->add('other\ notes.txt')->name);
    }

    public function testAnImageNeedsATierThatSees(): void
    {
        $files = $this->attachments();
        file_put_contents($this->root.'/shot.png', base64_decode(self::PNG));
        file_put_contents($this->root.'/a.txt', 'a');
        $files->add('a.txt');
        $files->assertSendable(false);

        $files->add('shot.png');
        $files->assertSendable(true);

        $this->expectException(AttachmentRefusedException::class);
        $this->expectExceptionMessage('cannot read images');
        $files->assertSendable(false);
    }

    public function testClearEmptiesTheList(): void
    {
        $files = $this->attachments();
        file_put_contents($this->root.'/a.txt', 'a');
        $files->add('a.txt');

        $files->clear();

        self::assertTrue($files->isEmpty());
        self::assertSame([], $files->all());
    }

    public function testAFilenameCannotInjectTerminalControls(): void
    {
        $files = $this->attachments();
        file_put_contents($this->root."/evil\x1b[31m.txt", 'a');

        self::assertStringNotContainsString("\x1b", $files->add("evil\x1b[31m.txt")->name);
    }
}

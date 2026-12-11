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

use App\Attachment\AttachmentStorage;
use App\Entity\ChatMessage;
use App\Entity\MessageAttachment;
use App\Entity\User;
use App\Enum\AttachmentKind;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

final class AttachmentStorageTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir().'/ada-attachments-'.bin2hex(random_bytes(4));
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->dir);
    }

    public function testItWritesUnderUploadsByTheUuidAndTheDetectedType(): void
    {
        $storage = new AttachmentStorage($this->dir.'/', new Filesystem());
        $image = new MessageAttachment(new User(), new ChatMessage(), AttachmentKind::Image, 'image/png', 3, 'evil.php');
        $uuid = $image->getUuid()->toRfc4122();

        $storage->write($image, AttachmentFixture::upload('x', 'png')->getPathname());

        $expected = \sprintf('%s/uploads/%s/%s.png', $this->dir, substr($uuid, -2), $uuid);
        self::assertSame($expected, $storage->path($image));
        self::assertFileExists($expected);
    }

    public function testADocumentGetsAnInertExtension(): void
    {
        $storage = new AttachmentStorage($this->dir, new Filesystem());
        $pdf = new MessageAttachment(new User(), new ChatMessage(), AttachmentKind::Document, 'application/pdf', 3, 'a.pdf');
        $text = new MessageAttachment(new User(), new ChatMessage(), AttachmentKind::Document, 'text/plain', 3, 'run.sh');

        self::assertStringEndsWith('.pdf', $storage->path($pdf));
        self::assertStringEndsWith('.txt', $storage->path($text));
    }

    public function testAnOfficeDocumentKeepsTheExtensionOfItsDetectedType(): void
    {
        $storage = new AttachmentStorage($this->dir, new Filesystem());
        $xlsx = new MessageAttachment(new User(), new ChatMessage(), AttachmentKind::Document, 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', 3, 'evil.php');
        $odt = new MessageAttachment(new User(), new ChatMessage(), AttachmentKind::Document, 'application/vnd.oasis.opendocument.text', 3, 'a');

        self::assertStringEndsWith('.xlsx', $storage->path($xlsx));
        self::assertStringEndsWith('.odt', $storage->path($odt));
    }

    public function testDeleteRemovesTheFileAndToleratesAMissingOne(): void
    {
        $storage = new AttachmentStorage($this->dir, new Filesystem());
        $text = new MessageAttachment(new User(), new ChatMessage(), AttachmentKind::Document, 'text/plain', 3, 'a.txt');
        $storage->write($text, AttachmentFixture::upload('x', 'abc')->getPathname());

        $storage->delete($text);
        $storage->delete($text);

        self::assertFileDoesNotExist($storage->path($text));
    }
}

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

namespace App\Tests\Media;

use App\Entity\Conversation;
use App\Entity\GeneratedMedia;
use App\Entity\User;
use App\Enum\MediaKind;
use App\Media\GeneratedMediaStorage;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

final class GeneratedMediaStorageTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir().'/ada_media_'.uniqid();
    }

    protected function tearDown(): void
    {
        new Filesystem()->remove($this->dir);
    }

    private function image(string $mime = 'image/png'): GeneratedMedia
    {
        return new GeneratedMedia(new User(), new Conversation(), MediaKind::Image, $mime, 3, 'a cat', 'flux');
    }

    public function testItWritesUnderAFolderDerivedFromTheUuidWithTheRightExtension(): void
    {
        $storage = new GeneratedMediaStorage($this->dir, new Filesystem());
        $image = $this->image('image/webp');

        $storage->write($image, 'abc');

        $uuid = $image->getUuid()->toRfc4122();

        self::assertSame(\sprintf('%s/%s/%s.webp', $this->dir, substr($uuid, -2), $uuid), $storage->path($image));
        self::assertSame('abc', file_get_contents($storage->path($image)));
    }

    public function testItDeletesTheFileAndToleratesAMissingOne(): void
    {
        $storage = new GeneratedMediaStorage($this->dir.'/', new Filesystem());
        $image = $this->image();
        $storage->write($image, 'abc');

        $storage->delete($image);
        self::assertFileDoesNotExist($storage->path($image));

        $storage->delete($image);
    }
}

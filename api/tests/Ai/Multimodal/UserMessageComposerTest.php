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

namespace App\Tests\Ai\Multimodal;

use App\Ai\Multimodal\UserMessageComposer;
use App\Attachment\AttachmentStorage;
use App\Entity\ChatMessage;
use App\Entity\MessageAttachment;
use App\Entity\User;
use App\Enum\AttachmentKind;
use App\Tests\Attachment\AttachmentFixture;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\AI\Platform\Message\Content\Image;
use Symfony\AI\Platform\Message\Content\Text;
use Symfony\Component\Filesystem\Filesystem;

final class UserMessageComposerTest extends TestCase
{
    private string $dir;
    private AttachmentStorage $storage;
    private UserMessageComposer $composer;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir().'/ada-composer-'.bin2hex(random_bytes(4));
        $this->storage = new AttachmentStorage($this->dir, new Filesystem());
        $this->composer = new UserMessageComposer($this->storage, new NullLogger());
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->dir);
    }

    private function message(string $text): ChatMessage
    {
        return (new ChatMessage())->setRole('user')->setContent($text);
    }

    private function document(ChatMessage $message, string $name, ?string $text, bool $truncated = false): MessageAttachment
    {
        return (new MessageAttachment(new User(), $message, AttachmentKind::Document, 'text/plain', 10, $name))->setExtraction($text, $truncated);
    }

    private function image(ChatMessage $message, bool $onDisk = true): MessageAttachment
    {
        $image = new MessageAttachment(new User(), $message, AttachmentKind::Image, 'image/png', 10, 'chart.png');
        if ($onDisk) {
            $this->storage->write($image, AttachmentFixture::upload('x.png', AttachmentFixture::png())->getPathname());
        }

        return $image;
    }

    public function testAMessageWithoutFilesStaysAPlainText(): void
    {
        $content = $this->composer->compose($this->message('Hello'), [], true)->getContent();

        self::assertCount(1, $content);
        self::assertInstanceOf(Text::class, $content[0]);
        self::assertSame('Hello', $content[0]->getText());
    }

    public function testAnAuthoredMessageSaysWhoWroteIt(): void
    {
        $text = $this->composer->compose($this->message('Hello')->setAuthorName('Léa Martin'), [], true)->getContent()[0];

        self::assertInstanceOf(Text::class, $text);
        self::assertSame('[Léa Martin] Hello', $text->getText());
    }

    public function testADocumentIsInlinedAfterTheText(): void
    {
        $message = $this->message('Look at this');

        $text = $this->composer->compose($message, [$this->document($message, 'a.csv', "x,y\n1,2")], false)->getContent()[0];

        self::assertInstanceOf(Text::class, $text);
        self::assertSame("Look at this\n\n--- Attached file: a.csv ---\nx,y\n1,2\n--- End of attached file: a.csv ---", $text->getText());
    }

    public function testATruncatedDocumentSaysSo(): void
    {
        self::assertStringContainsString('--- Attached file: big.txt (truncated) ---', UserMessageComposer::textWithDocuments('', [$this->document($this->message(''), 'big.txt', 'abc', true)]));
    }

    public function testADocumentWithoutTextIsAnnouncedNotInvented(): void
    {
        $message = $this->message('What is in it?');

        self::assertSame(
            "What is in it?\n\n[Attached file scan.pdf: no text could be read from it]",
            UserMessageComposer::textWithDocuments('What is in it?', [$this->document($message, 'scan.pdf', null)]),
        );
    }

    public function testAnImageIsAContentPartForAModelThatSees(): void
    {
        $message = $this->message('What is this?');

        $content = $this->composer->compose($message, [$this->image($message)], true)->getContent();

        self::assertCount(2, $content);
        self::assertInstanceOf(Text::class, $content[0]);
        self::assertInstanceOf(Image::class, $content[1]);
    }

    public function testAnImageAloneNeedsNoText(): void
    {
        $message = $this->message('');

        $content = $this->composer->compose($message, [$this->image($message)], true)->getContent();

        self::assertCount(1, $content);
        self::assertInstanceOf(Image::class, $content[0]);
    }

    public function testAnImageIsOnlyMentionedForAModelThatCannotSee(): void
    {
        $message = $this->message('What is this?');

        $content = $this->composer->compose($message, [$this->image($message)], false)->getContent();

        self::assertCount(1, $content);
        self::assertInstanceOf(Text::class, $content[0]);
        self::assertSame("What is this?\n\n[Image attached but not shown, this model cannot see images: chart.png]", $content[0]->getText());
    }

    public function testAnImageMissingFromTheDiskIsSkipped(): void
    {
        $message = $this->message('What is this?');

        $content = $this->composer->compose($message, [$this->image($message, onDisk: false)], true)->getContent();

        self::assertCount(1, $content);
        self::assertInstanceOf(Text::class, $content[0]);
    }
}

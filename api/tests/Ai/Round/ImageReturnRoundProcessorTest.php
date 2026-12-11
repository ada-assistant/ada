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

namespace App\Tests\Ai\Round;

use App\Ai\ConversationContext;
use App\Ai\Round\ImageReturnRoundProcessor;
use App\Ai\Round\Round;
use App\Ai\Streaming\TurnStepCollector;
use App\Entity\Conversation;
use App\Entity\GeneratedMedia;
use App\Enum\MediaKind;
use App\Factory\ConversationFactory;
use App\Factory\UserFactory;
use App\Media\GeneratedMediaStorage;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\AI\Platform\Message\Content\Image;
use Symfony\AI\Platform\Message\Content\Text;
use Symfony\AI\Platform\Message\Message;
use Symfony\AI\Platform\Message\MessageBag;
use Symfony\AI\Platform\Message\ToolCallMessage;
use Symfony\AI\Platform\Message\UserMessage;
use Symfony\AI\Platform\Result\ToolCall;
use Symfony\AI\Platform\Result\ToolCallResult;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Zenstruck\Foundry\Attribute\ResetDatabase;

/**
 * config.test.json: the "medium" tier's model declares vision, "fast" does not.
 */
#[ResetDatabase]
final class ImageReturnRoundProcessorTest extends KernelTestCase
{
    private const string PNG_BASE64 = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR4nGNgYGD4DwABBAEAfbLI3wAAAABJRU5ErkJggg==';

    private EntityManagerInterface $em;
    private GeneratedMediaStorage $storage;
    private TurnStepCollector $steps;
    private ImageReturnRoundProcessor $processor;

    protected function setUp(): void
    {
        $container = self::getContainer();
        $this->em = $container->get(EntityManagerInterface::class);
        $this->storage = $container->get(GeneratedMediaStorage::class);
        $this->steps = $container->get(TurnStepCollector::class);
        $this->processor = $container->get(ImageReturnRoundProcessor::class);
    }

    private function conversation(string $tier): Conversation
    {
        $conversation = ConversationFactory::createOne(['owner' => UserFactory::createOne(), 'model' => $tier]);
        self::getContainer()->get(ConversationContext::class)->set($conversation);

        return $conversation;
    }

    /** the image the turn drew, noted on its step as ImageGenerateTool does */
    private function drawn(Conversation $conversation, bool $withFile = true): GeneratedMedia
    {
        $image = new GeneratedMedia($conversation->getOwner(), $conversation, MediaKind::Image, 'image/png', 70, 'a cat', 'flux');
        $this->em->persist($image);
        $this->em->flush();
        if ($withFile) {
            $this->storage->write($image, (string) base64_decode(self::PNG_BASE64));
        }

        $this->steps->begin(1, (int) $conversation->getId(), 's');
        $this->steps->open('image_generate', null);
        $this->steps->attachMedia($image->getUuid()->toRfc4122(), MediaKind::Image);
        $this->steps->close(true);

        return $image;
    }

    private function bagAfterTheTool(): MessageBag
    {
        $call = new ToolCall('c1', 'image_generate', ['prompt' => 'a cat']);

        return new MessageBag(
            Message::forSystem('Base.'),
            Message::ofUser('draw a cat'),
            Message::ofAssistant(new ToolCallResult([$call])),
            Message::ofToolCall($call, '{"status":"shown_to_user"}'),
        );
    }

    public function testATierWithoutVisionIsNotShownTheImage(): void
    {
        $this->drawn($this->conversation('fast'));
        $bag = $this->bagAfterTheTool();

        $this->processor->process(new Round('m', $bag));

        self::assertCount(4, $bag->getMessages());
    }

    public function testATierWithVisionGetsTheImageAfterTheToolResults(): void
    {
        $image = $this->drawn($this->conversation('medium'));
        $bag = $this->bagAfterTheTool();

        $this->processor->process(new Round('m', $bag));

        $messages = $bag->getMessages();
        self::assertCount(5, $messages);
        self::assertInstanceOf(ToolCallMessage::class, $messages[3]);
        $shown = $messages[4];
        self::assertInstanceOf(UserMessage::class, $shown);
        self::assertSame($image->getUuid()->toRfc4122(), $shown->getMetadata()->get('ada_image_returned'));
        $parts = $shown->getContent();
        self::assertInstanceOf(Text::class, $parts[0]);
        self::assertInstanceOf(Image::class, $parts[1]);
        self::assertSame(base64_decode(self::PNG_BASE64), $parts[1]->asBinary());
    }

    public function testTheImageIsShownOnlyOnce(): void
    {
        $this->drawn($this->conversation('medium'));
        $bag = $this->bagAfterTheTool();
        $round = new Round('m', $bag);

        $this->processor->process($round);
        $this->processor->process($round);

        self::assertCount(5, $bag->getMessages());

        // the model answers with another tool call: the bag ends on tool results again, still nothing to add
        $call = new ToolCall('c2', 'web_fetch', []);
        $bag->add(Message::ofAssistant(new ToolCallResult([$call])));
        $bag->add(Message::ofToolCall($call, '{}'));
        $this->processor->process($round);

        self::assertCount(7, $bag->getMessages());
    }

    public function testNothingIsAddedUnlessTheBagEndsOnToolResults(): void
    {
        $this->drawn($this->conversation('medium'));
        $bag = new MessageBag(Message::forSystem('Base.'), Message::ofUser('draw a cat'));

        $this->processor->process(new Round('m', $bag));

        self::assertCount(2, $bag->getMessages());
    }

    public function testAMissingFileIsSkippedWithoutFailingTheTurn(): void
    {
        $this->drawn($this->conversation('medium'), withFile: false);
        $bag = $this->bagAfterTheTool();

        $this->processor->process(new Round('m', $bag));

        self::assertCount(4, $bag->getMessages());
    }

    public function testAnImageOfAnotherConversationIsNeverShown(): void
    {
        $other = ConversationFactory::createOne(['owner' => UserFactory::createOne()]);
        $foreign = $this->drawn($other);
        $mine = $this->conversation('medium');
        // the step lists the foreign image, as a forged or stale step would
        $this->steps->begin(1, (int) $mine->getId(), 's');
        $this->steps->open('image_generate', null);
        $this->steps->attachMedia($foreign->getUuid()->toRfc4122(), MediaKind::Image);
        $this->steps->close(true);
        $bag = $this->bagAfterTheTool();

        $this->processor->process(new Round('m', $bag));

        self::assertCount(4, $bag->getMessages());
    }

    public function testWithoutAConversationNothingHappens(): void
    {
        self::getContainer()->get(ConversationContext::class)->reset();
        $bag = $this->bagAfterTheTool();

        $this->processor->process(new Round('m', $bag));

        self::assertCount(4, $bag->getMessages());
    }
}

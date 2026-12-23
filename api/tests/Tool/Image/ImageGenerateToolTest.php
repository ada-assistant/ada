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

namespace App\Tests\Tool\Image;

use App\Ai\ConversationContext;
use App\Ai\Round\Round;
use App\Ai\Round\ToolGatingRoundProcessor;
use App\Ai\Streaming\TurnStepCollector;
use App\Artifact\StorageQuota;
use App\Entity\Conversation;
use App\Entity\GeneratedMedia;
use App\Enum\MediaKind;
use App\Factory\ConversationFactory;
use App\Factory\UserFactory;
use App\Media\GeneratedMediaRecorder;
use App\Media\GeneratedMediaStorage;
use App\Media\ImageGenerator;
use App\Quota\TokenQuotaManager;
use App\Tests\Media\MediaTestHelpers;
use App\Tool\Image\ImageGenerateTool;
use App\Tool\Support\SetupAwareToolRegistry;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\NullLogger;
use Symfony\AI\Platform\Message\MessageBag;
use Symfony\AI\Platform\Tool\ExecutionReference;
use Symfony\AI\Platform\Tool\Tool;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Zenstruck\Foundry\Attribute\ResetDatabase;

#[ResetDatabase]
final class ImageGenerateToolTest extends KernelTestCase
{
    use MediaTestHelpers;

    private string $dir;
    private TurnStepCollector $steps;
    private Conversation $conversation;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir().'/ada_tool_media_'.uniqid();
        $this->steps = new TurnStepCollector(new MockClock());
        $this->conversation = ConversationFactory::createOne(['owner' => UserFactory::createOne()]);
    }

    protected function tearDown(): void
    {
        new Filesystem()->remove($this->dir);
    }

    private function tool(?MockHttpClient $client = null, ?EntityManagerInterface $em = null, bool $configured = true, int $quotaCost = 0): ImageGenerateTool
    {
        $client ??= new MockHttpClient(static fn () => new MockResponse(json_encode(['data' => [['b64_json' => self::PNG_BASE64]]], \JSON_THROW_ON_ERROR), ['response_headers' => ['content-type: application/json']]));
        $generator = new ImageGenerator($configured ? $this->endpoint(MediaKind::Image, $client, [], 'k', quotaCost: $quotaCost) : $this->inertEndpoint(MediaKind::Image));

        $context = new ConversationContext();
        $context->set($this->conversation);
        $recorder = new GeneratedMediaRecorder($context, new GeneratedMediaStorage($this->dir, new Filesystem()), $em ?? self::getContainer()->get(EntityManagerInterface::class), $this->steps, self::getContainer()->get(TokenQuotaManager::class), new NullLogger(), self::getContainer()->get(StorageQuota::class));

        return new ImageGenerateTool($generator, $recorder);
    }

    public function testItStoresTheImageAndAttachesItToTheOpenStep(): void
    {
        $this->steps->begin(1, 1, 's');
        $this->steps->open('image_generate', null);

        $output = json_decode($this->tool()->__invoke('a lighthouse at dusk'), true, flags: \JSON_THROW_ON_ERROR);

        $em = self::getContainer()->get(EntityManagerInterface::class);
        $images = $em->getRepository(GeneratedMedia::class)->findAll();
        self::assertCount(1, $images);
        self::assertSame('image/png', $images[0]->getMimeType());
        self::assertSame('a lighthouse at dusk', $images[0]->getPrompt());
        self::assertSame('the-model', $images[0]->getModel());
        self::assertSame(MediaKind::Image, $images[0]->getKind());
        self::assertSame($this->conversation->getId(), $images[0]->getConversation()?->getId());
        self::assertSame([['id' => $images[0]->getUuid()->toRfc4122(), 'kind' => 'image']], $this->steps->steps()[0]['media']);

        $storage = new GeneratedMediaStorage($this->dir, new Filesystem());
        self::assertSame(base64_decode(self::PNG_BASE64), file_get_contents($storage->path($images[0])));

        self::assertSame('shown_to_user', $output['status']);
        self::assertStringNotContainsString($images[0]->getUuid()->toRfc4122(), json_encode($output));
    }

    public function testTheGenerationIsBilledToTheConversationOwner(): void
    {
        $this->tool(quotaCost: 2000)->__invoke('a lighthouse');

        $usage = self::getContainer()->get(TokenQuotaManager::class)->getUsage($this->conversation->getOwner());
        self::assertSame(2000, $usage->outputUsed);
        self::assertSame(0, $usage->inputUsed);
    }

    public function testNothingIsGeneratedOnceTheQuotaIsUsedUp(): void
    {
        $owner = $this->conversation->getOwner();
        $owner->setOutputTokenQuota(1000);
        self::getContainer()->get(TokenQuotaManager::class)->recordMedia($owner, ['input' => 0, 'output' => 1000, 'raw_input' => 0, 'raw_output' => 0, 'model' => 'flux']);

        $called = false;
        $client = new MockHttpClient(static function () use (&$called) {
            $called = true;

            return new MockResponse('{}');
        });

        try {
            $this->tool($client, quotaCost: 2000)->__invoke('a lighthouse');
            self::fail('expected an exception');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('quota', $e->getMessage());
            self::assertStringContainsString('Do not retry', $e->getMessage());
        }

        self::assertFalse($called);
        self::assertSame([], self::getContainer()->get(EntityManagerInterface::class)->getRepository(GeneratedMedia::class)->findAll());
    }

    public function testItSendsTheRequestedSize(): void
    {
        $body = null;
        $client = new MockHttpClient(static function (string $method, string $url, array $options) use (&$body) {
            $body = json_decode($options['body'], true);

            return new MockResponse(json_encode(['data' => [['b64_json' => self::PNG_BASE64]]], \JSON_THROW_ON_ERROR), ['response_headers' => ['content-type: application/json']]);
        });

        $this->tool($client)->__invoke('a cat', '1536x1024');

        self::assertSame('1536x1024', $body['size']);
    }

    public function testItRejectsAnEmptyPromptAndAMalformedSize(): void
    {
        $tool = $this->tool();

        try {
            $tool->__invoke('  ');
            self::fail('expected an exception');
        } catch (\InvalidArgumentException $e) {
            self::assertStringContainsString('"prompt"', $e->getMessage());
        }

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('"size"');
        $tool->__invoke('a cat', 'big');
    }

    public function testItKeepsNoFileWhenThePersistenceFails(): void
    {
        $em = $this->createStub(EntityManagerInterface::class);
        $em->method('flush')->willThrowException(new \RuntimeException('database down'));

        try {
            $this->tool(null, $em)->__invoke('a cat');
            self::fail('expected an exception');
        } catch (\RuntimeException $e) {
            self::assertSame('database down', $e->getMessage());
        }

        self::assertSame([], glob($this->dir.'/*/*') ?: []);
    }

    public function testItIsWithheldFromTheModelUnlessAnImageModelIsConfigured(): void
    {
        $offered = new Tool(new ExecutionReference(ImageGenerateTool::class), 'image_generate', 'description');

        foreach ([true, false] as $configured) {
            $round = new Round('gpt', new MessageBag(), ['tools' => [$offered]]);
            new ToolGatingRoundProcessor(new SetupAwareToolRegistry([$this->tool(null, null, $configured)]))->process($round);

            self::assertSame($configured ? [$offered] : [], $round->getOptions()['tools'] ?? []);
        }
    }

    public function testCalledAnywayWithoutAnImageModelItFailsWithAMessageTheModelCanRead(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('No image model is configured.');

        $this->tool(null, null, false)->__invoke('a cat');
    }

    public function testItIsSetUpOnlyWithAnImageModel(): void
    {
        self::assertTrue($this->tool()->isSetUp());
        self::assertFalse($this->tool(null, null, false)->isSetUp());
    }
}

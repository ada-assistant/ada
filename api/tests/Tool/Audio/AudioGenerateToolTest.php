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

namespace App\Tests\Tool\Audio;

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
use App\Media\AudioGenerator;
use App\Media\GeneratedMediaRecorder;
use App\Media\GeneratedMediaStorage;
use App\Quota\TokenQuotaManager;
use App\Tests\Media\MediaTestHelpers;
use App\Tool\Audio\AudioGenerateTool;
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
use Zenstruck\Foundry\Attribute\ResetDatabase;

#[ResetDatabase]
final class AudioGenerateToolTest extends KernelTestCase
{
    use MediaTestHelpers;

    private string $dir;
    private TurnStepCollector $steps;
    private Conversation $conversation;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir().'/ada_tool_audio_'.uniqid();
        $this->steps = new TurnStepCollector(new MockClock());
        $this->conversation = ConversationFactory::createOne(['owner' => UserFactory::createOne()]);
    }

    protected function tearDown(): void
    {
        new Filesystem()->remove($this->dir);
    }

    private function tool(bool $configured = true, ?EntityManagerInterface $em = null): AudioGenerateTool
    {
        $client = new MockHttpClient(fn () => $this->binary(self::mp3(), 'audio/mpeg'));
        $endpoint = $configured ? $this->endpoint(MediaKind::Audio, $client, [], 'k') : $this->inertEndpoint(MediaKind::Audio);

        $context = new ConversationContext();
        $context->set($this->conversation);
        $recorder = new GeneratedMediaRecorder($context, new GeneratedMediaStorage($this->dir, new Filesystem()), $em ?? self::getContainer()->get(EntityManagerInterface::class), $this->steps, self::getContainer()->get(TokenQuotaManager::class), new NullLogger(), self::getContainer()->get(StorageQuota::class));

        return new AudioGenerateTool(new AudioGenerator($endpoint), $recorder);
    }

    public function testItStoresTheFileAndAttachesItToTheOpenStep(): void
    {
        $this->steps->begin(1, 1, 's');
        $this->steps->open('audio_generate', null);

        $output = json_decode($this->tool()->__invoke('Bonjour tout le monde'), true, flags: \JSON_THROW_ON_ERROR);

        $media = self::getContainer()->get(EntityManagerInterface::class)->getRepository(GeneratedMedia::class)->findAll();
        self::assertCount(1, $media);
        self::assertSame(MediaKind::Audio, $media[0]->getKind());
        self::assertSame('Bonjour tout le monde', $media[0]->getPrompt());
        self::assertSame('the-model', $media[0]->getModel());
        self::assertSame($this->conversation->getId(), $media[0]->getConversation()?->getId());
        self::assertSame([['id' => $media[0]->getUuid()->toRfc4122(), 'kind' => 'audio']], $this->steps->steps()[0]['media']);
        self::assertSame(self::mp3(), file_get_contents(new GeneratedMediaStorage($this->dir, new Filesystem())->path($media[0])));

        self::assertSame('shown_to_user', $output['status']);
        self::assertStringNotContainsString($media[0]->getUuid()->toRfc4122(), json_encode($output));
    }

    public function testItRejectsAnEmptyArgument(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('"text"');

        $this->tool()->__invoke('  ');
    }

    public function testItIsWithheldFromTheModelUnlessAModelIsConfigured(): void
    {
        $offered = new Tool(new ExecutionReference(AudioGenerateTool::class), 'audio_generate', 'description');

        foreach ([true, false] as $configured) {
            $round = new Round('gpt', new MessageBag(), ['tools' => [$offered]]);
            new ToolGatingRoundProcessor(new SetupAwareToolRegistry([$this->tool($configured)]))->process($round);

            self::assertSame($configured ? [$offered] : [], $round->getOptions()['tools'] ?? []);
        }
    }

    public function testCalledAnywayWithoutAModelItFailsWithAMessageTheModelCanRead(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('No audio model is configured.');

        $this->tool(false)->__invoke('Bonjour tout le monde');
    }

    public function testItIsSetUpOnlyWithAModel(): void
    {
        self::assertTrue($this->tool()->isSetUp());
        self::assertFalse($this->tool(false)->isSetUp());
    }
}

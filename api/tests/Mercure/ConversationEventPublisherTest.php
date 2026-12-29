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

namespace App\Tests\Mercure;

use App\Entity\Conversation;
use App\Entity\ToolApprovalRequest;
use App\Entity\User;
use App\Entity\UserDevice;
use App\Enum\ApprovalStatus;
use App\Enum\ConversationSurface;
use App\Mercure\ConversationEventPublisher;
use App\Repository\ConversationRepository;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Mercure\HubInterface;
use Symfony\Component\Mercure\Update;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The JSON event stream is emitted on a second Mercure topic for every conversation, web or device.
 */
final class ConversationEventPublisherTest extends TestCase
{
    public function testEventPublishedForAConversationWithoutDevice(): void
    {
        $data = null;
        $hub = $this->createMock(HubInterface::class);
        $hub->expects(self::once())->method('publish')->willReturnCallback(static function (Update $update) use (&$data): string {
            $data = (string) $update->getData();

            return '';
        });

        $publisher = $this->publisherFor($this->conversationWithoutDevice(), $hub);

        $publisher->publishTurnComplete(1, 42);

        self::assertNotNull($data);
        self::assertSame(['conversation_id' => 42, 'type' => 'turn_complete'], json_decode($data, true, flags: \JSON_THROW_ON_ERROR));
    }

    /**
     * @param list<string> $expected
     */
    #[DataProvider('topicsBySurface')]
    public function testATerminalConversationIsPublishedWhereTheBrowserDoesNotListenUnlessShared(ConversationSurface $surface, bool $webVisible, array $expected): void
    {
        $topics = null;
        $hub = $this->createStub(HubInterface::class);
        $hub->method('publish')->willReturnCallback(static function (Update $update) use (&$topics): string {
            $topics = $update->getTopics();
            self::assertTrue($update->isPrivate());

            return '';
        });
        $conversation = $this->conversationWithoutDevice()->setSurface($surface)->setWebVisible($webVisible);

        $this->publisherFor($conversation, $hub)->publishTurnComplete(7, 42);

        self::assertSame($expected, $topics);
    }

    /**
     * @return iterable<string, array{ConversationSurface, bool, list<string>}>
     */
    public static function topicsBySurface(): iterable
    {
        yield 'a web conversation' => [ConversationSurface::WEB, false, ['user/7/conversation/42/events']];
        yield 'a terminal conversation' => [ConversationSurface::CLI, false, ['user/7/terminal/42/events']];
        yield 'a terminal conversation shared with the web app' => [ConversationSurface::CLI, true, ['user/7/terminal/42/events', 'user/7/conversation/42/events']];
        yield 'a messaging thread' => [ConversationSurface::DIRECT, false, ['user/7/conversation/42/events']];
    }

    public function testUserMessageCarriesItsCreationDate(): void
    {
        $decoded = $this->publishedPayload(static fn (ConversationEventPublisher $p) => $p->publishUserMessage(1, 42, 'hi', 7, new \DateTimeImmutable('2026-10-03T10:00:00+00:00')));

        self::assertSame('2026-10-03T10:00:00+00:00', $decoded['created_at']);
        self::assertSame(42, $decoded['conversation_id']);
    }

    public function testAConnectorAuthRequestCarriesTheConnectorAndItsLabel(): void
    {
        $decoded = $this->publishedPayload(static fn (ConversationEventPublisher $p) => $p->publishConnectorAuthRequired(1, 42, 5, 'Cookbook'));

        self::assertSame(['conversation_id' => 42, 'type' => 'connector_auth_required', 'connector_id' => 5, 'label' => 'Cookbook'], $decoded);
    }

    public function testErrorCarriesTheTierName(): void
    {
        $decoded = $this->publishedPayload(static fn (ConversationEventPublisher $p) => $p->publishError(1, 42, 'boom', null, true, 'fast'));

        self::assertSame('fast', $decoded['tier_name']);
    }

    public function testStepsAreEnrichedWithTheToolLabelAndIcon(): void
    {
        $step = ['tool' => 'web_search', 'detail' => '“ada”', 'started_at' => '2026-10-05T10:00:00+00:00', 'ended_at' => null, 'ok' => null];

        $decoded = $this->publishedPayload(static fn (ConversationEventPublisher $p) => $p->publishSteps(1, 42, '42-0', [$step]));

        self::assertSame('42-0', $decoded['stream_id']);
        self::assertSame('web_search', $decoded['steps'][0]['tool']);
        self::assertSame('“ada”', $decoded['steps'][0]['detail']);
        self::assertArrayHasKey('label', $decoded['steps'][0]);
        self::assertStringStartsWith('lucide:', $decoded['steps'][0]['icon']);
        self::assertNull($decoded['steps'][0]['ok']);
    }

    public function testAResumedTurnNamesTheAnswerItGoesOnFromAndItsSteps(): void
    {
        $step = ['tool' => 'web_search', 'detail' => null, 'started_at' => '2026-10-05T10:00:00+00:00', 'ended_at' => '2026-10-05T10:00:01+00:00', 'ok' => true];

        $decoded = $this->publishedPayload(static fn (ConversationEventPublisher $p) => $p->resumeAssistantStream(1, 42, '42-2', 17, [$step]));

        self::assertSame(['assistant_resumed', '42-2', 17], [$decoded['type'], $decoded['stream_id'], $decoded['message_id']]);
        self::assertSame(['web_search'], array_column($decoded['steps'], 'tool'));
        self::assertArrayHasKey('label', $decoded['steps'][0]);
    }

    public function testADelegationCarriesTheCallsOfItsSubTask(): void
    {
        $call = ['tool' => 'web_fetch', 'detail' => 'example.org', 'started_at' => '2026-10-05T10:00:01+00:00', 'ended_at' => null, 'ok' => null];
        $step = ['tool' => 'delegate_task', 'detail' => null, 'started_at' => '2026-10-05T10:00:00+00:00', 'ended_at' => null, 'ok' => null, 'children' => [$call]];

        $decoded = $this->publishedPayload(static fn (ConversationEventPublisher $p) => $p->publishSteps(1, 42, '42-0', [$step]));

        self::assertSame('web_fetch', $decoded['steps'][0]['children'][0]['tool']);
        self::assertStringStartsWith('lucide:', $decoded['steps'][0]['children'][0]['icon']);
        self::assertSame([], $decoded['steps'][0]['children'][0]['children']);
    }

    public function testStepsCarryTheMediaTheyMade(): void
    {
        $uuid = '0198a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a5b';
        $drawn = ['tool' => 'image_generate', 'detail' => null, 'started_at' => '2026-10-05T10:00:00+00:00', 'ended_at' => '2026-10-05T10:00:09+00:00', 'ok' => true, 'media' => [['id' => $uuid, 'kind' => 'audio']]];
        $plain = ['tool' => 'web_search', 'detail' => null, 'started_at' => '2026-10-05T10:00:00+00:00', 'ended_at' => null, 'ok' => null];

        $decoded = $this->publishedPayload(static fn (ConversationEventPublisher $p) => $p->publishSteps(1, 42, '42-0', [$drawn, $plain]));

        self::assertSame([['id' => $uuid, 'kind' => 'audio', 'url' => '/api/web/media/'.$uuid, 'filename' => null, 'size' => null]], $decoded['steps'][0]['media']);
        self::assertSame([], $decoded['steps'][1]['media']);
    }

    public function testAFileStepCarriesItsNameAndSize(): void
    {
        $uuid = '0198a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a5b';
        $step = ['tool' => 'csv_create', 'detail' => null, 'started_at' => '2026-10-05T10:00:00+00:00', 'ended_at' => '2026-10-05T10:00:01+00:00', 'ok' => true, 'media' => [['id' => $uuid, 'kind' => 'file', 'filename' => 'a.csv', 'size' => 12]]];

        $decoded = $this->publishedPayload(static fn (ConversationEventPublisher $p) => $p->publishSteps(1, 42, '42-0', [$step]));

        self::assertSame([['id' => $uuid, 'kind' => 'file', 'url' => '/api/web/media/'.$uuid, 'filename' => 'a.csv', 'size' => 12]], $decoded['steps'][0]['media']);
    }

    public function testTheFinalFrameCarriesUsageAndAnUpdateNeverDoes(): void
    {
        $usage = ['prompt_tokens' => 10, 'completion_tokens' => 2, 'cached_tokens' => 0, 'context_tokens' => 12];

        $final = $this->publishedPayload(static fn (ConversationEventPublisher $p) => $p->updateAssistantStream(1, 42, '42-0', 'x', true, null, [], false, null, null, $usage));
        $update = $this->publishedPayload(static fn (ConversationEventPublisher $p) => $p->updateAssistantStream(1, 42, '42-0', 'x'));

        self::assertSame($usage, $final['usage']);
        self::assertArrayNotHasKey('usage', $update);
    }

    public function testAnUpdateWithoutStepsLeavesTheFieldNull(): void
    {
        $decoded = $this->publishedPayload(static fn (ConversationEventPublisher $p) => $p->updateAssistantStream(1, 42, '42-0', 'x'));

        self::assertNull($decoded['steps']);
    }

    /**
     * @param callable(ConversationEventPublisher): void $call
     *
     * @return array<string, mixed>
     */
    private function publishedPayload(callable $call): array
    {
        $data = null;
        $hub = $this->createStub(HubInterface::class);
        $hub->method('publish')->willReturnCallback(static function (Update $update) use (&$data): string {
            $data = (string) $update->getData();

            return '';
        });

        $call($this->publisherFor($this->conversationWithoutDevice(), $hub));

        self::assertNotNull($data);

        return json_decode($data, true, flags: \JSON_THROW_ON_ERROR);
    }

    public function testEventPublishedOnAnOwnerScopedDeviceEventsTopic(): void
    {
        $publishedUpdate = null;
        $hub = $this->createMock(HubInterface::class);
        $hub->expects(self::once())->method('publish')->willReturnCallback(static function (Update $update) use (&$publishedUpdate): string {
            $publishedUpdate = $update;

            return '';
        });

        $publisher = $this->publisherFor($this->conversationWithDevice(userId: 45, conversationId: 99), $hub);

        $publisher->publishUserMessage(45, 99, 'hi', null);

        self::assertInstanceOf(Update::class, $publishedUpdate);
        self::assertStringContainsString('user/45/conversation/99/events', $publishedUpdate->getTopics()[0]);
        self::assertTrue($publishedUpdate->isPrivate());
    }

    /**
     * @return iterable<string, array{0: callable(ConversationEventPublisher): void, 1: string}>
     */
    public static function eventTypeCases(): iterable
    {
        yield 'user message' => [static fn (ConversationEventPublisher $p) => $p->publishUserMessage(1, 42, 'hi', null), 'user_message'];
        yield 'typing' => [static fn (ConversationEventPublisher $p) => $p->publishTyping(1, 42), 'typing'];
        yield 'typing cleared' => [static fn (ConversationEventPublisher $p) => $p->clearTyping(1, 42), 'typing_cleared'];
        yield 'assistant start' => [static fn (ConversationEventPublisher $p) => $p->startAssistantStream(1, 42, '42-0', '', null, false), 'assistant_start'];
        yield 'assistant update' => [static fn (ConversationEventPublisher $p) => $p->updateAssistantStream(1, 42, '42-0', 'partial', false, null, [], false, null), 'assistant_update'];
        yield 'assistant final' => [static fn (ConversationEventPublisher $p) => $p->updateAssistantStream(1, 42, '42-0', 'done', true, null, [], false, null), 'assistant_final'];
        yield 'assistant steps' => [static fn (ConversationEventPublisher $p) => $p->publishSteps(1, 42, '42-0', []), 'assistant_steps'];
        yield 'assistant removed' => [static fn (ConversationEventPublisher $p) => $p->removeAssistantStream(1, 42, '42-0'), 'assistant_removed'];
        yield 'error' => [static fn (ConversationEventPublisher $p) => $p->publishError(1, 42, 'boom', null, true), 'error'];
        yield 'approval removed' => [static fn (ConversationEventPublisher $p) => $p->removeToolApprovalRequest(1, 42, 7), 'approval_removed'];
        yield 'turn complete' => [static fn (ConversationEventPublisher $p) => $p->publishTurnComplete(1, 42), 'turn_complete'];
    }

    /**
     * @param callable(ConversationEventPublisher): void $call
     */
    #[DataProvider('eventTypeCases')]
    public function testEachMethodProducesItsExpectedType(callable $call, string $expectedType): void
    {
        $data = null;
        $hub = $this->createMock(HubInterface::class);
        $hub->expects(self::once())->method('publish')->willReturnCallback(static function (Update $update) use (&$data): string {
            $data = (string) $update->getData();

            return '';
        });

        $publisher = $this->publisherFor($this->conversationWithDevice(), $hub);

        $call($publisher);

        self::assertNotNull($data);
        /** @var array<string, mixed> $decoded */
        $decoded = json_decode($data, true, flags: \JSON_THROW_ON_ERROR);
        self::assertSame($expectedType, $decoded['type']);
    }

    public function testApprovalRequestCarriesFullArgumentsAndStickiness(): void
    {
        $data = null;
        $hub = $this->createStub(HubInterface::class);
        $hub->method('publish')->willReturnCallback(static function (Update $update) use (&$data): string {
            $data = (string) $update->getData();

            return '';
        });

        $request = (new ToolApprovalRequest())
            ->setToolName('device_macbook_read')
            ->setToolLabel('tool.activity.default')
            ->setArgumentsSummary('path: /etc/hosts')
            ->setArguments(['path' => '/etc/hosts'])
            ->setStatus(ApprovalStatus::PENDING);

        $translator = $this->createStub(TranslatorInterface::class);
        $translator->method('trans')->willReturnArgument(0);

        $conversationRepository = $this->createStub(ConversationRepository::class);
        $conversationRepository->method('find')->willReturn($this->conversationWithDevice());

        $publisher = EventPublisherFactory::create($hub, $conversationRepository, $translator);
        $publisher->publishToolApprovalRequest(1, 42, $request);

        self::assertNotNull($data);
        /** @var array<string, mixed> $decoded */
        $decoded = json_decode($data, true, flags: \JSON_THROW_ON_ERROR);
        self::assertSame('approval_request', $decoded['type']);
        self::assertSame(['path' => '/etc/hosts'], $decoded['arguments']);
        self::assertSame('path: /etc/hosts', $decoded['arguments_summary']);
        self::assertArrayHasKey('created_at', $decoded);
    }

    private function conversationWithoutDevice(): Conversation
    {
        $conversation = (new Conversation())->setOwner(new User());
        (new \ReflectionProperty(Conversation::class, 'id'))->setValue($conversation, 42);

        return $conversation;
    }

    private function conversationWithDevice(int $userId = 1, int $conversationId = 42): Conversation
    {
        $owner = new User();
        (new \ReflectionProperty(User::class, 'id'))->setValue($owner, $userId);

        $device = (new UserDevice())->setUser($owner)->setName('MacBook')->setSlug('macbook')->setPlatform('darwin')->setTokenHash('h');

        $conversation = (new Conversation())->setOwner($owner)->setDevice($device);
        (new \ReflectionProperty(Conversation::class, 'id'))->setValue($conversation, $conversationId);

        return $conversation;
    }

    private function publisherFor(Conversation $conversation, ?HubInterface $hub = null): ConversationEventPublisher
    {
        $conversationRepository = $this->createStub(ConversationRepository::class);
        $conversationRepository->method('find')->willReturn($conversation);

        $translator = $this->createStub(TranslatorInterface::class);
        $translator->method('trans')->willReturnArgument(0);

        return EventPublisherFactory::create($hub ?? $this->createMock(HubInterface::class), $conversationRepository, $translator);
    }
}

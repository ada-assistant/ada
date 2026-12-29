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

namespace App\Tests\Ai;

use App\Ai\AgentFactory;
use App\Ai\Citation\CitationRegistry;
use App\Ai\Context\TokenEstimator;
use App\Ai\ConversationContext;
use App\Ai\ConversationErrorRecorder;
use App\Ai\ConversationRunner;
use App\Ai\Debug\PromptFingerprintCollector;
use App\Ai\Debug\PromptFingerprintStore;
use App\Ai\Event\ConversationTurnEnded;
use App\Ai\History\ApprovalResumption;
use App\Ai\History\ApprovedCallRunner;
use App\Ai\History\ConversationHistoryBuilder;
use App\Ai\History\ToolRoundReplayPolicy;
use App\Ai\History\ToolRounds;
use App\Ai\Multimodal\UserMessageComposer;
use App\Ai\Streaming\AssistantStreamer;
use App\Ai\Streaming\ChatCancellation;
use App\Ai\Streaming\EmptyAnswerRescuer;
use App\Ai\Streaming\RunningTurnStore;
use App\Ai\Streaming\TurnStepCollector;
use App\Ai\Subagent\SubagentScope;
use App\Ai\Tier\ConfiguredTiers;
use App\Attachment\AttachmentStorage;
use App\Entity\ChatMessage;
use App\Entity\Conversation;
use App\Entity\User;
use App\Enum\ConversationType;
use App\Memory\MemoryLlm;
use App\Memory\WorkingMemoryRefresher;
use App\Mercure\ConversationEventPublisher;
use App\Mercure\UserEventPublisher;
use App\Message\GenerateConversationTitle;
use App\Message\UserMessage;
use App\Messenger\ChatTurnLock;
use App\Quota\TokenQuotaManager;
use App\Repository\ChatMessageRepository;
use App\Repository\ConversationRepository;
use App\Repository\MessageAttachmentRepository;
use App\Repository\ToolApprovalRequestRepository;
use App\Schedule\ScheduledRunScope;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use Psr\Log\LoggerInterface;
use Psr\Log\LogLevel;
use Psr\Log\NullLogger;
use Symfony\AI\Agent\AgentInterface;
use Symfony\AI\Agent\Execution\Execution;
use Symfony\AI\Agent\Execution\Update\Progress;
use Symfony\AI\Agent\Execution\Update\Result as UpdateResult;
use Symfony\AI\Agent\MockAgent;
use Symfony\AI\Agent\Toolbox\ToolboxInterface;
use Symfony\AI\Platform\FinishReason\FinishReason;
use Symfony\AI\Platform\FinishReason\FinishReasonCase;
use Symfony\AI\Platform\Message\Message;
use Symfony\AI\Platform\Message\MessageBag;
use Symfony\AI\Platform\Message\UserMessage as AiUserMessage;
use Symfony\AI\Platform\Result\Stream\Delta\TextDelta;
use Symfony\AI\Platform\Result\Stream\Delta\ThinkingDelta;
use Symfony\AI\Platform\Result\Stream\Delta\ToolCallStart;
use Symfony\AI\Platform\Result\StreamResult;
use Symfony\AI\Platform\Result\TextResult;
use Symfony\AI\Platform\Result\ToolCall;
use Symfony\AI\Platform\Result\ToolCallResult;
use Symfony\AI\Platform\TokenUsage\TokenUsage;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

final class ConversationRunnerTest extends TestCase
{
    private static function makeStreamResult(string $text): StreamResult
    {
        $generator = (static function () use ($text): \Generator {
            yield new TextDelta($text);
        })();

        return new StreamResult($generator);
    }

    private static function makeStreamResultWithUsage(string $text, TokenUsage $usage): StreamResult
    {
        $result = self::makeStreamResult($text);
        $result->getMetadata()->add('token_usage', $usage);

        return $result;
    }

    /**
     * Builds a stream out of an explicit, mixed sequence of deltas (text and tool
     * starts) so the runner's indicator handling can be exercised end to end.
     */
    private static function makeStreamResultFrom(object ...$deltas): StreamResult
    {
        $generator = (static function () use ($deltas): \Generator {
            yield from $deltas;
        })();

        return new StreamResult($generator);
    }

    private static function makeConversation(int $id, ?User $owner = null, ?string $title = null): Conversation
    {
        $conversation = new Conversation();
        (new \ReflectionProperty(Conversation::class, 'id'))->setValue($conversation, $id);

        if (null !== $owner) {
            $conversation->setOwner($owner);
        }

        if (null !== $title) {
            $conversation->setTitle($title);
        }

        return $conversation;
    }

    private static function makeUser(int $id): User
    {
        $user = new User();
        (new \ReflectionProperty(User::class, 'id'))->setValue($user, $id);

        return $user;
    }

    /**
     * @param list<object>|null $persisted filled with every entity handed to EntityManager::persist()
     */
    private function buildRunner(
        AgentInterface $agent,
        ?Conversation $existingConversation = null,
        ?ConversationEventPublisher $streamPublisher = null,
        ?MessageBusInterface $messageBus = null,
        int $messageCount = 0,
        int $nonErrorAssistantCount = 0,
        ?array &$persisted = null,
        ?WorkingMemoryRefresher $workingMemoryRefresher = null,
        ?UserEventPublisher $userEvents = null,
        ?LoggerInterface $logger = null,
        ?SubagentScope $subagentScope = null,
        ?RunningTurnStore $runningTurns = null,
        ?EventDispatcherInterface $events = null,
        ?ScheduledRunScope $runScope = null,
    ): ConversationRunner {
        $translator = $this->createStub(TranslatorInterface::class);
        $translator->method('trans')->willReturnCallback(static fn (string $id): string => 'intro:'.$id);

        $conversationRepo = $this->createStub(ConversationRepository::class);
        $conversationRepo->method('find')->willReturn($existingConversation);

        $chatMessageRepo = $this->createStub(ChatMessageRepository::class);
        // findNonErrorAfterId is used by the rolling-window store method.
        $chatMessageRepo->method('findNonErrorAfterId')->willReturn([]);
        $chatMessageRepo->method('count')->willReturn($messageCount);
        // countNonErrorAssistant drives isFirstExchange: 0 = first exchange, >=1 = subsequent.
        $chatMessageRepo->method('countNonErrorAssistant')->willReturn($nonErrorAssistantCount);

        $em = $this->createStub(EntityManagerInterface::class);
        $em->method('flush');
        // ConversationErrorRecorder bails out on a closed manager, which would swallow error rows
        $em->method('isOpen')->willReturn(true);
        $em->method('wrapInTransaction')->willReturnCallback(static fn (callable $fn) => $fn());
        $em->method('persist')->willReturnCallback(static function (object $entity) use (&$persisted): void {
            if (null !== $persisted) {
                $persisted[] = $entity;
            }
        });

        // WorkingMemoryRefresher: WorkingMemoryRefresher is final; build a real instance
        // with mocks configured so countNonErrorAfterId returns 0, well below the threshold,
        // ensuring compactIfNeeded() is always a no-op in runner unit tests — unless the caller
        // passed one of its own to exercise an actual fold (see testCompactionDoesNotMarkActivityEvenWhenItFires).
        if (null === $workingMemoryRefresher) {
            $chatRepoForRefresher = $this->createStub(ChatMessageRepository::class);
            $chatRepoForRefresher->method('countNonErrorAfterId')->willReturn(0);
            $workingMemoryRefresher = new WorkingMemoryRefresher(
                $chatRepoForRefresher,
                $this->createStub(ConversationRepository::class),
                $this->createStub(MemoryLlm::class),
                new TokenEstimator(),
                keepRecent: 5,
                bufferThreshold: 10,
            );
        }

        if (null === $messageBus) {
            $messageBus = $this->createStub(MessageBusInterface::class);
            $messageBus->method('dispatch')->willReturn(new Envelope(new \stdClass()));
        }

        $streamPublisher ??= $this->createStub(ConversationEventPublisher::class);

        $agentFactory = $this->createStub(AgentFactory::class);
        $agentFactory->method('agentFor')->willReturn($agent);

        $tokenQuotaManager = $this->createStub(TokenQuotaManager::class);
        $tokenQuotaManager->method('isExhausted')->willReturn(false);

        $attachmentRepo = $this->createStub(MessageAttachmentRepository::class);
        $attachmentRepo->method('findByMessages')->willReturn([]);

        $errorRecorder = new ConversationErrorRecorder($em, $conversationRepo, new NullLogger(), $streamPublisher, $this->createStub(UserEventPublisher::class));

        $configuredTiers = new ConfiguredTiers(['fast' => [
            'platform' => 'p',
            'model' => 'm',
            'options' => [],
            'reasoning' => null,
            'privacy' => 'public',
            'label' => 'Fast',
            'description' => '',
            'quota_multiplier' => 1.0,
            'is_default' => true,
            'inline_memory' => true,
            'vision' => false,
        ]]);

        $streamer = new AssistantStreamer(
            $agentFactory,
            $streamPublisher,
            $configuredTiers,
            $errorRecorder,
            new ChatCancellation(new ArrayAdapter()),
            new PromptFingerprintCollector(),
            new PromptFingerprintStore(new ArrayAdapter()),
            new TurnStepCollector(new MockClock()),
            new RunningTurnStore(new ArrayAdapter()),
            new CitationRegistry(),
            $this->createStub(EmptyAnswerRescuer::class),
            $this->createStub(ChatTurnLock::class),
            new NullLogger(),
            0.08,
        );

        return new ConversationRunner(
            $em,
            $conversationRepo,
            $chatMessageRepo,
            $workingMemoryRefresher,
            $messageBus,
            new ConversationContext(),
            $logger ?? new NullLogger(),
            $streamPublisher,
            $tokenQuotaManager,
            new ConversationHistoryBuilder($chatMessageRepo, $attachmentRepo),
            $errorRecorder,
            $streamer,
            $configuredTiers,
            $userEvents ?? $this->createStub(UserEventPublisher::class),
            new UserMessageComposer(new AttachmentStorage(sys_get_temp_dir(), new Filesystem()), new NullLogger()),
            $attachmentRepo,
            $subagentScope ?? new SubagentScope(),
            $translator,
            $runningTurns ?? new RunningTurnStore(new ArrayAdapter()),
            $events ?? new EventDispatcher(),
            $runScope ?? new ScheduledRunScope(),
            new ApprovalResumption($chatMessageRepo, $this->createStub(ToolApprovalRequestRepository::class), $this->createStub(ToolRoundReplayPolicy::class)),
            new ApprovedCallRunner($this->createStub(ToolboxInterface::class)),
        );
    }

    /**
     * @param list<object> $dispatched
     */
    private function capturingBus(array &$dispatched): MessageBusInterface
    {
        $messageBus = $this->createStub(MessageBusInterface::class);
        $messageBus->method('dispatch')
            ->willReturnCallback(static function (object $msg) use (&$dispatched): Envelope {
                $dispatched[] = $msg;

                return new Envelope($msg);
            });

        return $messageBus;
    }

    // -------------------------------------------------------------------------
    // Assistant-response persistence (shared by run() and runScheduledTask())
    // -------------------------------------------------------------------------

    /**
     * @param list<object> $persisted
     */
    private static function persistedAssistantMessage(array $persisted): ?ChatMessage
    {
        foreach ($persisted as $entity) {
            if ($entity instanceof ChatMessage) {
                return $entity;
            }
        }

        return null;
    }

    public function testRunClearsTheRunningTurnWhateverTheOutcome(): void
    {
        $store = new RunningTurnStore(new ArrayAdapter());
        $store->save(1, '1-0', []);

        $agent = new MockAgent(['Hello' => self::makeStreamResultFrom(new TextDelta('Hi'))]);
        $runner = $this->buildRunner($agent, self::makeConversation(1, self::makeUser(1)), runningTurns: $store);
        $runner->run(new UserMessage('Hello', 1), self::makeUser(1));

        self::assertNull($store->get(1));
    }

    /**
     * @param list<ConversationTurnEnded> $ended
     */
    private static function turnEndListener(array &$ended): EventDispatcher
    {
        $dispatcher = new EventDispatcher();
        $dispatcher->addListener(ConversationTurnEnded::class, static function (ConversationTurnEnded $event) use (&$ended): void {
            $ended[] = $event;
        });

        return $dispatcher;
    }

    public function testTheEndOfATurnIsAnnouncedWithItsAnswer(): void
    {
        $agent = new MockAgent(['Hello' => self::makeStreamResultFrom(new TextDelta('Hi'))]);
        $ended = [];
        $persisted = [];
        $runner = $this->buildRunner($agent, self::makeConversation(1, self::makeUser(1)), persisted: $persisted, events: self::turnEndListener($ended));

        $runner->run(new UserMessage('Hello', 1), self::makeUser(1));

        self::assertCount(1, $ended);
        self::assertSame(1, $ended[0]->conversationId);
        self::assertSame(self::persistedAssistantMessage($persisted)?->getId(), $ended[0]->assistantMessageId);
    }

    public function testTheEndOfATurnIsAnnouncedEvenWhenItFailed(): void
    {
        $agent = new MockAgent(['Hello' => static fn () => throw new \RuntimeException('boom')]);
        $ended = [];
        $runner = $this->buildRunner($agent, self::makeConversation(1, self::makeUser(1)), events: self::turnEndListener($ended));

        $runner->run(new UserMessage('Hello', 1), self::makeUser(1));

        self::assertEquals([new ConversationTurnEnded(1)], $ended);
    }

    public function testAFailingListenerDoesNotFailTheTurn(): void
    {
        $agent = new MockAgent(['Hello' => self::makeStreamResultFrom(new TextDelta('Hi'))]);
        $dispatcher = new EventDispatcher();
        $dispatcher->addListener(ConversationTurnEnded::class, static fn () => throw new \RuntimeException('relay down'));
        $persisted = [];
        $runner = $this->buildRunner($agent, self::makeConversation(1, self::makeUser(1)), persisted: $persisted, events: $dispatcher);

        $runner->run(new UserMessage('Hello', 1), self::makeUser(1));

        self::assertNotNull(self::persistedAssistantMessage($persisted));
    }

    public function testTheEndOfAScheduledTurnIsAnnouncedWhetherItAnsweredOrNot(): void
    {
        $ended = [];
        $channel = self::makeConversation(1, self::makeUser(1));

        $this->buildRunner(new MockAgent(['Do it' => self::makeStreamResultFrom(new TextDelta('Done'))]), $channel, events: self::turnEndListener($ended))
            ->runScheduledTask($channel, 'Daily briefing', 'Do it', self::makeUser(1));
        $this->buildRunner(new MockAgent(['Do it' => self::makeStreamResultFrom(new ToolCallStart('call_1', 'web_search'))]), $channel, events: self::turnEndListener($ended))
            ->runScheduledTask($channel, 'Daily briefing', 'Do it', self::makeUser(1));

        self::assertCount(2, $ended);
        self::assertSame([1, 1], array_map(static fn (ConversationTurnEnded $e): int => $e->conversationId, $ended));
    }

    public function testRunPersistsNothingWhenTheTurnProducedNoOutput(): void
    {
        $agent = new MockAgent(['Hello' => self::makeStreamResultFrom(new ToolCallStart('call_1', 'web_search'))]);

        $persisted = [];
        $runner = $this->buildRunner($agent, self::makeConversation(1, self::makeUser(1)), persisted: $persisted);
        $runner->run(new UserMessage('Hello', 1), self::makeUser(1));

        self::assertNull(self::persistedAssistantMessage($persisted));
    }

    public function testRunDoesNotMarkActivityOnAToolOnlyTurn(): void
    {
        // a tool-only turn persists no ChatMessage and shows the user nothing: it must not move
        // lastActivityAt, or the conversation would light up unread with nothing new to read
        $agent = new MockAgent(['Hello' => self::makeStreamResultFrom(new ToolCallStart('call_1', 'web_search'))]);

        $conversation = self::makeConversation(1, self::makeUser(1));
        $before = $conversation->getLastActivityAt();

        $runner = $this->buildRunner($agent, $conversation);
        $runner->run(new UserMessage('Hello', 1), self::makeUser(1));

        self::assertSame($before, $conversation->getLastActivityAt());
    }

    public function testTheToolRoundsOfATurnAreKeptWithItsAnswerExceptOnAScheduledChannel(): void
    {
        $agent = static fn (): AgentInterface => new class implements AgentInterface {
            public function call(string|MessageBag|AiUserMessage $input, array $options = []): Execution
            {
                return new Execution(static function () use ($input): \Generator {
                    \assert($input instanceof MessageBag);
                    $call = new ToolCall('call_1', 'web_fetch', ['url' => 'https://example.org']);
                    $input->add(Message::ofAssistant(new ToolCallResult([$call])));
                    $input->add(Message::ofToolCall($call, 'The page.'));

                    yield new Progress('delta', 'Received a streamed delta.', new TextDelta('It says hello.'));
                    yield new UpdateResult(new TextResult(''));
                }, true);
            }

            public function getName(): string
            {
                return 'fake';
            }
        };

        $persisted = [];
        $this->buildRunner($agent(), self::makeConversation(1, self::makeUser(1)), persisted: $persisted)->run(new UserMessage('Hello', 1), self::makeUser(1));
        $rounds = ToolRounds::decode(self::persistedAssistantMessage($persisted)?->getToolRounds());
        self::assertSame('web_fetch', $rounds[0]['calls'][0]['name'] ?? null);
        self::assertSame('The page.', $rounds[0]['results'][0]['content'] ?? null);

        $persisted = [];
        $channel = self::makeConversation(1, self::makeUser(1))->setType(ConversationType::SCHEDULED);
        $this->buildRunner($agent(), $channel, persisted: $persisted)->runScheduledTask($channel, 'Watch', 'Do it', self::makeUser(1));
        $message = self::persistedAssistantMessage($persisted);
        self::assertSame('It says hello.', $message?->getContent());
        self::assertNull($message->getToolRounds());
    }

    public function testRunPersistsContentAndLeavesReasoningNullWhenEmpty(): void
    {
        $agent = new MockAgent(['Hello' => self::makeStreamResult('Hello there.')]);

        $persisted = [];
        $runner = $this->buildRunner($agent, self::makeConversation(1, self::makeUser(1)), persisted: $persisted);
        $runner->run(new UserMessage('Hello', 1), self::makeUser(1));

        $message = self::persistedAssistantMessage($persisted);
        self::assertNotNull($message);
        self::assertSame('Hello there.', $message->getContent());
        self::assertNull($message->getReasoning());
    }

    public function testRunRecordsTheLastRequestsSizeOnTheConversation(): void
    {
        $agent = new MockAgent(['Hello' => self::makeStreamResultWithUsage('Hello there.', new TokenUsage(promptTokens: 700, completionTokens: 30))]);
        $conversation = self::makeConversation(1, self::makeUser(1));

        $runner = $this->buildRunner($agent, $conversation);
        $runner->run(new UserMessage('Hello', 1), self::makeUser(1));

        self::assertSame(730, $conversation->getContextTokens());
    }

    public function testRunClearsTheContextSizeWhenTheBackendReportedNoUsage(): void
    {
        $agent = new MockAgent(['Hello' => self::makeStreamResult('Hello there.')]);
        $conversation = self::makeConversation(1, self::makeUser(1))->setContextTokens(999);

        $runner = $this->buildRunner($agent, $conversation);
        $runner->run(new UserMessage('Hello', 1), self::makeUser(1));

        self::assertNull($conversation->getContextTokens());
    }

    public function testRunStampsTheResolvedTierOnTheAssistantRow(): void
    {
        $agent = new MockAgent(['Hello' => self::makeStreamResult('Hello there.')]);
        $conversation = self::makeConversation(1, self::makeUser(1));

        $persisted = [];
        $runner = $this->buildRunner($agent, $conversation, persisted: $persisted);
        $runner->run(new UserMessage('Hello', 1), self::makeUser(1));

        $message = self::persistedAssistantMessage($persisted);
        self::assertNotNull($message);
        self::assertSame('fast', $message->getModel());
        self::assertNull($message->getReasoningMode());
    }

    public function testRunPersistsReasoningOnlyTurnInsteadOfDroppingIt(): void
    {
        // the gemma-4 failure mode: no visible text, only a reasoning trace — must still be kept.
        $agent = new MockAgent(['Hello' => self::makeStreamResultFrom(new ThinkingDelta('Reasoning only, no visible answer.'))]);

        $persisted = [];
        $runner = $this->buildRunner($agent, self::makeConversation(1, self::makeUser(1)), persisted: $persisted);
        $runner->run(new UserMessage('Hello', 1), self::makeUser(1));

        $message = self::persistedAssistantMessage($persisted);
        self::assertNotNull($message);
        self::assertSame('', $message->getContent());
        self::assertSame('Reasoning only, no visible answer.', $message->getReasoning());
    }

    public function testRunPersistsContentAndReasoningTogether(): void
    {
        $agent = new MockAgent(['Hello' => self::makeStreamResultFrom(
            new ThinkingDelta('The chain of thought.'),
            new TextDelta('Final answer.'),
        )]);

        $persisted = [];
        $runner = $this->buildRunner($agent, self::makeConversation(1, self::makeUser(1)), persisted: $persisted);
        $runner->run(new UserMessage('Hello', 1), self::makeUser(1));

        $message = self::persistedAssistantMessage($persisted);
        self::assertNotNull($message);
        self::assertSame('Final answer.', $message->getContent());
        self::assertSame('The chain of thought.', $message->getReasoning());
    }

    public function testRunPersistsOnlyTheFinalSegmentWhenTextPrecedesAToolCall(): void
    {
        // chat gets the same treatment as scheduled tasks: the persisted message is the answer,
        // not the "let me check…" preamble glued in front of it
        $agent = new MockAgent(['Hello' => self::makeStreamResultFrom(
            new TextDelta('Let me check the weather.'),
            new ToolCallStart('call_1', 'weather_forecast'),
            new TextDelta('It is 22°C and sunny.'),
        )]);

        $persisted = [];
        $runner = $this->buildRunner($agent, self::makeConversation(1, self::makeUser(1)), persisted: $persisted);
        $runner->run(new UserMessage('Hello', 1), self::makeUser(1));

        $message = self::persistedAssistantMessage($persisted);
        self::assertNotNull($message);
        self::assertSame('It is 22°C and sunny.', $message->getContent());
    }

    /**
     * The bug this pins down: compactIfNeeded() is an LLM call, so by the time it flushes the
     * conversation, the last Mercure frame of the turn is long gone — with nothing published
     * behind it for the client to re-mark the conversation read against. If the compaction moved
     * lastActivityAt (or, worse, moved it a second time after the assistant reply already had),
     * a conversation the user was actively reading would come back unread with no client-side
     * signal to catch it.
     */
    public function testCompactionDoesNotMarkActivityEvenWhenItFires(): void
    {
        $agent = new MockAgent(['Hello' => self::makeStreamResult('Final answer.')]);

        $oldRow = new ChatMessage();
        (new \ReflectionProperty(ChatMessage::class, 'id'))->setValue($oldRow, 1);
        $oldRow->setRole('user')->setContent('An older message.');

        $chatRepoForRefresher = $this->createStub(ChatMessageRepository::class);
        $chatRepoForRefresher->method('countNonErrorAfterId')->willReturn(5);
        $chatRepoForRefresher->method('findNonErrorAfterId')->willReturn([$oldRow]);

        $memoryLlm = $this->createStub(MemoryLlm::class);
        $memoryLlm->method('foldWorkingSummary')->willReturn('A folded summary.');

        $foldRepository = $this->createStub(ConversationRepository::class);
        $foldRepository->method('persistFold')->willReturn(true);

        $workingMemoryRefresher = new WorkingMemoryRefresher(
            $chatRepoForRefresher,
            $foldRepository,
            $memoryLlm,
            new TokenEstimator(),
            keepRecent: 0,
            bufferThreshold: 1,
        );

        $conversation = self::makeConversation(1, self::makeUser(1));

        $persisted = [];
        $runner = $this->buildRunner($agent, $conversation, persisted: $persisted, workingMemoryRefresher: $workingMemoryRefresher);
        $runner->run(new UserMessage('Hello', 1), self::makeUser(1));

        // the fixture must actually exercise the fold, or the assertion below proves nothing
        self::assertNotNull($conversation->getSummary(), 'the compaction never fired; fix the fixture');

        $message = self::persistedAssistantMessage($persisted);
        self::assertNotNull($message);
        // identity, not just equality: lastActivityAt is exactly the reply's own createdAt, proving
        // the compaction's later flush did not touch it at all
        self::assertSame($message->getCreatedAt(), $conversation->getLastActivityAt());
    }

    public function testAnAutomaticFoldIsAnnouncedAndNoFoldMeansNoAnnouncement(): void
    {
        foreach ([[5, 1], [0, 0]] as [$unsummarized, $announcements]) {
            $oldRow = new ChatMessage();
            (new \ReflectionProperty(ChatMessage::class, 'id'))->setValue($oldRow, 1);
            $oldRow->setRole('user')->setContent('An older message.');

            $chatRepoForRefresher = $this->createStub(ChatMessageRepository::class);
            $chatRepoForRefresher->method('countNonErrorAfterId')->willReturn($unsummarized);
            $chatRepoForRefresher->method('findNonErrorAfterId')->willReturn([$oldRow]);

            $memoryLlm = $this->createStub(MemoryLlm::class);
            $memoryLlm->method('foldWorkingSummary')->willReturn('A folded summary.');

            $foldRepository = $this->createStub(ConversationRepository::class);
            $foldRepository->method('persistFold')->willReturn(true);

            $refresher = new WorkingMemoryRefresher($chatRepoForRefresher, $foldRepository, $memoryLlm, new TokenEstimator(), keepRecent: 0, bufferThreshold: 1);

            $publisher = $this->createMock(ConversationEventPublisher::class);
            $publisher->expects($this->exactly($announcements))->method('publishCompacted')->with(1, 1, 1);

            $runner = $this->buildRunner(new MockAgent(['Hello' => self::makeStreamResult('Final answer.')]), self::makeConversation(1, self::makeUser(1)), streamPublisher: $publisher, workingMemoryRefresher: $refresher);
            $runner->run(new UserMessage('Hello', 1), self::makeUser(1));
        }
    }

    // a conversation moved to a model with a smaller budget no longer fits: it is folded before it is sent
    public function testAConversationPastItsBudgetIsFoldedBeforeTheTurnIsSent(): void
    {
        $rows = [];
        foreach ([1, 2, 3, 4] as $id) {
            $row = (new ChatMessage())->setRole(0 === $id % 2 ? 'assistant' : 'user')->setContent(str_repeat('x', 300));
            (new \ReflectionProperty(ChatMessage::class, 'id'))->setValue($row, $id);
            $rows[] = $row;
        }
        $after = static fn (int $watermark): array => array_values(array_filter($rows, static fn (ChatMessage $m): bool => $m->getId() > $watermark));
        $chatRepository = $this->createStub(ChatMessageRepository::class);
        $chatRepository->method('findNonErrorAfterId')->willReturnCallback(static fn (Conversation $c, int $watermark): array => $after($watermark));
        $chatRepository->method('sumReplayLengthAfterId')->willReturnCallback(static fn (Conversation $c, int $watermark): int => 300 * \count($after($watermark)));

        /** @var list<object> $persisted */
        $persisted = [];
        $answeredWhenFolded = null;
        $memoryLlm = $this->createStub(MemoryLlm::class);
        $memoryLlm->method('foldWorkingSummary')->willReturnCallback(static function () use (&$persisted, &$answeredWhenFolded): string {
            $answeredWhenFolded = [] !== array_filter($persisted, static fn (object $entity): bool => $entity instanceof ChatMessage);

            return 'A folded summary.';
        });
        $foldRepository = $this->createStub(ConversationRepository::class);
        $foldRepository->method('persistFold')->willReturn(true);

        // 400 tokens of dialogue against a budget of 200
        $refresher = new WorkingMemoryRefresher($chatRepository, $foldRepository, $memoryLlm, new TokenEstimator(), keepRecent: 1, bufferThreshold: 10, contextBudgetTokens: 200);
        $publisher = $this->createMock(ConversationEventPublisher::class);
        $publisher->expects($this->once())->method('publishCompacted')->with(1, 1, 3);

        $conversation = self::makeConversation(1, self::makeUser(1));
        $runner = $this->buildRunner(new MockAgent(['Hello' => self::makeStreamResult('Final answer.')]), $conversation, streamPublisher: $publisher, persisted: $persisted, workingMemoryRefresher: $refresher);
        $runner->run(new UserMessage('Hello', 1), self::makeUser(1));

        self::assertFalse($answeredWhenFolded, 'the fold ran after the answer');
        self::assertSame(3, $conversation->getSummarizedUntilId());
    }

    /**
     * @param list<object> $persisted
     */
    private static function persistedErrorMessage(array $persisted): ?ChatMessage
    {
        foreach ($persisted as $entity) {
            if ($entity instanceof ChatMessage && $entity->isError()) {
                return $entity;
            }
        }

        return null;
    }

    public function testScheduledTaskFailsWhenTheTurnProducedNoFinalAnswer(): void
    {
        // the final text is the only thing the user ever sees: a "✓ executed" line here would
        // hide a task that silently does nothing
        $agent = new MockAgent(['Do it' => self::makeStreamResultFrom(new ToolCallStart('call_1', 'web_search'))]);

        $persisted = [];
        $channel = self::makeConversation(1, self::makeUser(1));
        $runner = $this->buildRunner($agent, $channel, persisted: $persisted);
        $result = $runner->runScheduledTask($channel, 'Daily briefing', 'Do it', self::makeUser(1));

        self::assertFalse($result->success);
        self::assertSame('Task "Daily briefing" ended without producing a final answer.', $result->errorMessage);
        self::assertNull($result->output);

        $error = self::persistedErrorMessage($persisted);
        self::assertNotNull($error);
        self::assertSame('Task "Daily briefing" ended without producing a final answer.', $error->getContent());
    }

    public function testAScheduledTurnThatAskedForSilenceAndWroteNothingIsASilentRunWithNoBubble(): void
    {
        $scope = new ScheduledRunScope();
        $scope->staySilent('Price unchanged at 449 €');

        $agent = new MockAgent(['Do it' => self::makeStreamResultFrom(new ToolCallStart('call_1', 'web_fetch'))]);
        $persisted = [];
        $channel = self::makeConversation(1, self::makeUser(1));
        $runner = $this->buildRunner($agent, $channel, persisted: $persisted, runScope: $scope);

        $result = $runner->runScheduledTask($channel, 'Price watch', 'Do it', self::makeUser(1));

        self::assertTrue($result->success);
        self::assertTrue($result->silent);
        self::assertSame('Price unchanged at 449 €', $result->output);
        self::assertNull($result->assistantMessageId);
        self::assertNull(self::persistedErrorMessage($persisted));
        self::assertSame([], array_filter($persisted, static fn (object $e): bool => $e instanceof ChatMessage));
    }

    public function testAZeroWidthSpaceIsNoAnswerEither(): void
    {
        $scope = new ScheduledRunScope();
        $scope->staySilent('Quiet');

        $agent = new MockAgent(['Do it' => self::makeStreamResultFrom(new ToolCallStart('call_1', 'web_fetch'), new TextDelta("\u{200B}"))]);
        $channel = self::makeConversation(1, self::makeUser(1));
        $runner = $this->buildRunner($agent, $channel, runScope: $scope);

        self::assertTrue($runner->runScheduledTask($channel, 'Price watch', 'Do it', self::makeUser(1))->silent);
    }

    public function testAScheduledTurnThatAskedForSilenceButWroteAnAnswerDeliversTheAnswer(): void
    {
        $scope = new ScheduledRunScope();
        $scope->staySilent('nothing');

        $agent = new MockAgent(['Do it' => self::makeStreamResultFrom(new TextDelta('The price dropped to 399 €'))]);
        $persisted = [];
        $channel = self::makeConversation(1, self::makeUser(1));
        $runner = $this->buildRunner($agent, $channel, persisted: $persisted, runScope: $scope);

        $result = $runner->runScheduledTask($channel, 'Price watch', 'Do it', self::makeUser(1));

        self::assertTrue($result->success);
        self::assertFalse($result->silent);
        self::assertSame('The price dropped to 399 €', $result->output);
    }

    public function testAScheduledTurnThatWroteNothingAndAskedForNothingStillFails(): void
    {
        $agent = new MockAgent(['Do it' => self::makeStreamResultFrom(new ToolCallStart('call_1', 'web_fetch'))]);
        $channel = self::makeConversation(1, self::makeUser(1));
        $runner = $this->buildRunner($agent, $channel, runScope: new ScheduledRunScope());

        $result = $runner->runScheduledTask($channel, 'Price watch', 'Do it', self::makeUser(1));

        self::assertFalse($result->success);
        self::assertFalse($result->silent);
    }

    public function testScheduledTaskDeliversTheDelegatedReportsWhenTheModelWritesNoAnswer(): void
    {
        $scope = new SubagentScope();
        $scope->recordReport('Symfony 8.2 is out.');
        $scope->recordReport('PHP 8.6 adds a pipe operator.');

        $agent = new MockAgent(['Do it' => self::makeStreamResultFrom(new ToolCallStart('call_1', 'delegate_task'))]);
        $persisted = [];
        $channel = self::makeConversation(1, self::makeUser(1));
        $runner = $this->buildRunner($agent, $channel, persisted: $persisted, subagentScope: $scope);

        $result = $runner->runScheduledTask($channel, 'Veille tech', 'Do it', self::makeUser(1));

        self::assertTrue($result->success);
        self::assertSame("intro:scheduled_task.digest_intro\n\nSymfony 8.2 is out.\n\n---\n\nPHP 8.6 adds a pipe operator.", $result->output);
        self::assertNull(self::persistedErrorMessage($persisted));
    }

    public function testScheduledTaskFailureIsReportedAsAnErrorWithTheTurnContext(): void
    {
        $logger = new class extends AbstractLogger {
            /** @var list<array{level: mixed, message: string|\Stringable, context: array<mixed>}> */
            public array $records = [];

            public function log($level, string|\Stringable $message, array $context = []): void
            {
                $this->records[] = ['level' => $level, 'message' => $message, 'context' => $context];
            }
        };

        $agent = new MockAgent(['Do it' => self::makeStreamResultFrom(new ToolCallStart('call_1', 'rss_list_entries'))]);
        $channel = self::makeConversation(1, self::makeUser(1));
        $runner = $this->buildRunner($agent, $channel, logger: $logger);
        $runner->runScheduledTask($channel, 'Veille tech', 'Do it', self::makeUser(1));

        $errors = array_values(array_filter($logger->records, static fn (array $record): bool => 'A scheduled turn ended without a visible answer.' === $record['message']));
        self::assertCount(1, $errors);
        self::assertSame(LogLevel::ERROR, $errors[0]['level']);
        // steps come from the toolbox events, which the mock agent never fires
        self::assertSame([], $errors[0]['context']['tools']);
        self::assertSame(0, $errors[0]['context']['failed_tools']);
        self::assertArrayHasKey('finish_reason', $errors[0]['context']);
        self::assertSame(1, $errors[0]['context']['conversation_id']);
        self::assertArrayNotHasKey('exception', $errors[0]['context']);
    }

    public function testScheduledTaskFailureNamesReasoningAsTheCause(): void
    {
        $agent = new MockAgent(['Do it' => self::makeStreamResultFrom(new ThinkingDelta('Only a trace.'))]);

        $persisted = [];
        $channel = self::makeConversation(1, self::makeUser(1));
        $runner = $this->buildRunner($agent, $channel, persisted: $persisted);
        $result = $runner->runScheduledTask($channel, 'Digest', 'Do it', self::makeUser(1));

        self::assertFalse($result->success);
        self::assertStringContainsString('only internal reasoning', (string) $result->errorMessage);

        // the trace itself is kept for debugging, alongside the error row
        $message = self::persistedAssistantMessage($persisted);
        self::assertNotNull($message);
        self::assertSame('Only a trace.', $message->getReasoning());
        self::assertNotNull(self::persistedErrorMessage($persisted));
    }

    public function testScheduledTaskFailureCallsOutAnExhaustedOutputBudget(): void
    {
        $stream = self::makeStreamResultFrom(new ThinkingDelta('Thinking until the budget runs out…'));
        $stream->getMetadata()->add('finish_reason', new FinishReason(FinishReasonCase::LENGTH, 'length'));
        $agent = new MockAgent(['Do it' => $stream]);

        $channel = self::makeConversation(1, self::makeUser(1));
        $runner = $this->buildRunner($agent, $channel);
        $result = $runner->runScheduledTask($channel, 'Digest', 'Do it', self::makeUser(1));

        self::assertFalse($result->success);
        self::assertStringContainsString('entire output budget', (string) $result->errorMessage);
        self::assertStringContainsString('advanced.max_output_tokens', (string) $result->errorMessage);
    }

    public function testScheduledTaskOutputDropsThePreambleNarratedBeforeEachToolCall(): void
    {
        // a model narrating its plan ("I'll check each feed…") before every tool call must not
        // leak that narration into the run output / notification email — only the report after
        // the last tool call is the deliverable
        $agent = new MockAgent(['Do it' => self::makeStreamResultFrom(
            new TextDelta('I will now check the feeds.'),
            new ToolCallStart('call_1', 'rss_list_entries'),
            new TextDelta('# Weekly digest'."\n".'Here is the report.'),
        )]);

        $persisted = [];
        $channel = self::makeConversation(1, self::makeUser(1));
        $runner = $this->buildRunner($agent, $channel, persisted: $persisted);
        $result = $runner->runScheduledTask($channel, 'Digest', 'Do it', self::makeUser(1));

        self::assertTrue($result->success);
        self::assertSame("# Weekly digest\nHere is the report.", $result->output);
        $message = self::persistedAssistantMessage($persisted);
        self::assertNotNull($message);
        self::assertSame("# Weekly digest\nHere is the report.", $message->getContent());
    }

    public function testRunStartsAssistantStream(): void
    {
        $agent = new MockAgent(['Hello' => self::makeStreamResult('World')]);

        $streamPublisher = $this->createMock(ConversationEventPublisher::class);
        $streamPublisher->expects($this->once())->method('startAssistantStream');

        $runner = $this->buildRunner($agent, self::makeConversation(1, self::makeUser(1)), $streamPublisher);
        $runner->run(new UserMessage('Hello', 1), self::makeUser(1));
    }

    public function testRunPublishesFinalStreamedResponse(): void
    {
        $agent = new MockAgent(['Hello' => self::makeStreamResult('World response')]);

        $finalTexts = [];
        $streamPublisher = $this->createStub(ConversationEventPublisher::class);
        $streamPublisher->method('updateAssistantStream')
            ->willReturnCallback(static function (int $userId, int $conversationId, string $streamId, string $text, bool $final = false) use (&$finalTexts): void {
                if ($final) {
                    $finalTexts[] = $text;
                }
            });

        $runner = $this->buildRunner($agent, self::makeConversation(1, self::makeUser(1)), $streamPublisher);
        $runner->run(new UserMessage('Hello', 1), self::makeUser(1));

        $this->assertContains('World response', $finalTexts);
    }

    /**
     * publishTurnComplete() is what lets the client skip its read-mark debounce —
     * it must
     * fire once, and only after the turn's own final frame, or the client has nothing later than
     * the debounce to point a read mark at.
     */
    public function testRunPublishesTurnCompleteAfterTheFinalFrame(): void
    {
        $agent = new MockAgent(['Hello' => self::makeStreamResult('Final answer.')]);

        $calls = [];
        $streamPublisher = $this->createStub(ConversationEventPublisher::class);
        $streamPublisher->method('updateAssistantStream')->willReturnCallback(
            static function (int $userId, int $conversationId, string $streamId, string $text, bool $final = false) use (&$calls): void {
                $calls[] = 'updateAssistantStream:'.($final ? 'final' : 'partial');
            },
        );
        $streamPublisher->method('publishTurnComplete')->willReturnCallback(
            static function () use (&$calls): void {
                $calls[] = 'publishTurnComplete';
            },
        );

        $runner = $this->buildRunner($agent, self::makeConversation(1, self::makeUser(1)), $streamPublisher);
        $runner->run(new UserMessage('Hello', 1), self::makeUser(1));

        self::assertSame(['updateAssistantStream:final', 'publishTurnComplete'], $calls);
    }

    public function testTheSidebarSeesTheTurnStartAndEnd(): void
    {
        $agent = new MockAgent(['Hello' => self::makeStreamResult('Hi.')]);
        $signals = [];
        $userEvents = $this->createStub(UserEventPublisher::class);
        $userEvents->method('conversationTurn')->willReturnCallback(static function (Conversation $c, bool $running) use (&$signals): void {
            $signals[] = $running;
        });

        $this->buildRunner($agent, self::makeConversation(1, self::makeUser(1)), userEvents: $userEvents)->run(new UserMessage('Hello', 1), self::makeUser(1));

        self::assertSame([true, false], $signals);
    }

    public function testTheSidebarSeesTheTurnEndEvenWhenItFailed(): void
    {
        $agent = new MockAgent(['Hello' => static fn () => throw new \RuntimeException('boom')]);
        $signals = [];
        $userEvents = $this->createStub(UserEventPublisher::class);
        $userEvents->method('conversationTurn')->willReturnCallback(static function (Conversation $c, bool $running) use (&$signals): void {
            $signals[] = $running;
        });

        $this->buildRunner($agent, self::makeConversation(1, self::makeUser(1)), userEvents: $userEvents)->run(new UserMessage('Hello', 1), self::makeUser(1));

        self::assertSame([true, false], $signals);
    }

    public function testNoTurnSignalForAnUnknownConversation(): void
    {
        $userEvents = $this->createMock(UserEventPublisher::class);
        $userEvents->expects($this->never())->method('conversationTurn');

        $this->buildRunner(new MockAgent([]), null, userEvents: $userEvents)->run(new UserMessage('Hello', 1), self::makeUser(1));
    }

    public function testRunDoesNotPublishTurnCompleteOnAToolOnlyTurn(): void
    {
        // no ChatMessage persisted, nothing new to read — publishing the sentinel here would let
        // the client mark the conversation read against activity that never moved
        $agent = new MockAgent(['Hello' => self::makeStreamResultFrom(new ToolCallStart('call_1', 'web_search'))]);

        $streamPublisher = $this->createMock(ConversationEventPublisher::class);
        $streamPublisher->expects($this->never())->method('publishTurnComplete');

        $runner = $this->buildRunner($agent, self::makeConversation(1, self::makeUser(1)), $streamPublisher);
        $runner->run(new UserMessage('Hello', 1), self::makeUser(1));
    }

    /**
     * @param list<?string> $startTools  the tool name (or null) each startAssistantStream got
     * @param list<?string> $updateTools the tool name (or null) each updateAssistantStream got
     */
    private function trackingPublisher(array &$startTools, array &$updateTools, int &$removed, int &$typingCleared): ConversationEventPublisher
    {
        $streamPublisher = $this->createStub(ConversationEventPublisher::class);
        $streamPublisher->method('startAssistantStream')->willReturnCallback(
            static function (int $userId, int $conversationId, string $streamId, string $content = '', ?string $tool = null) use (&$startTools): void {
                $startTools[] = $tool;
            },
        );
        $streamPublisher->method('updateAssistantStream')->willReturnCallback(
            static function (int $userId, int $conversationId, string $streamId, string $text, bool $final = false, ?string $tool = null) use (&$updateTools): void {
                $updateTools[] = $tool;
            },
        );
        $streamPublisher->method('removeAssistantStream')->willReturnCallback(
            static function () use (&$removed): void {
                ++$removed;
            },
        );
        $streamPublisher->method('clearTyping')->willReturnCallback(
            static function () use (&$typingCleared): void {
                ++$typingCleared;
            },
        );

        return $streamPublisher;
    }

    public function testRunOpensSingleBubbleWhenToolRunsFirst(): void
    {
        // thinking → ToolCallStart → text: the bubble opens already showing the tool line
        // (replacing the typing indicator), then the same bubble streams the text. There
        // is never a separate tool bubble.
        $agent = new MockAgent(['Hello' => self::makeStreamResultFrom(
            new ToolCallStart('call_1', 'web_search'),
            new TextDelta('Here is the answer.'),
        )]);

        $startTools = [];
        $updateTools = [];
        $removed = 0;
        $typingCleared = 0;
        $publisher = $this->trackingPublisher($startTools, $updateTools, $removed, $typingCleared);

        $runner = $this->buildRunner($agent, self::makeConversation(1, self::makeUser(1)), $publisher);
        $runner->run(new UserMessage('Hello', 1), self::makeUser(1));

        // A single startAssistantStream, carrying the tool name (no separate tool bubble).
        self::assertSame(['web_search'], $startTools);
        self::assertSame(0, $removed);
        self::assertSame(0, $typingCleared);
    }

    public function testRunShowsToolLineInPlaceWhenToolRunsAfterText(): void
    {
        // text → ToolCallStart → text: the bubble opens on the first text (no tool), then
        // the tool line is shown under the text-so-far via updateAssistantStream, then
        // dropped when text resumes — all in the same bubble.
        $agent = new MockAgent(['Hello' => self::makeStreamResultFrom(
            new TextDelta('Looking… '),
            new ToolCallStart('call_1', 'web_search'),
            new TextDelta('here is the answer.'),
        )]);

        $startTools = [];
        $updateTools = [];
        $removed = 0;
        $typingCleared = 0;
        $publisher = $this->trackingPublisher($startTools, $updateTools, $removed, $typingCleared);

        $runner = $this->buildRunner($agent, self::makeConversation(1, self::makeUser(1)), $publisher);
        $runner->run(new UserMessage('Hello', 1), self::makeUser(1));

        self::assertSame([null], $startTools);
        self::assertContains('web_search', $updateTools);
        self::assertSame(0, $removed);
    }

    public function testRunRemovesBubbleOnToolOnlyTurn(): void
    {
        // A tool runs but no text is produced: the bubble (showing the tool line) is
        // removed at the end of the turn so nothing stays frozen on screen.
        $agent = new MockAgent(['Hello' => self::makeStreamResultFrom(
            new ToolCallStart('call_1', 'web_search'),
        )]);

        $startTools = [];
        $updateTools = [];
        $removed = 0;
        $typingCleared = 0;
        $publisher = $this->trackingPublisher($startTools, $updateTools, $removed, $typingCleared);

        $runner = $this->buildRunner($agent, self::makeConversation(1, self::makeUser(1)), $publisher);
        $runner->run(new UserMessage('Hello', 1), self::makeUser(1));

        self::assertSame(['web_search'], $startTools);
        self::assertSame(1, $removed);
    }

    public function testRunIgnoresUnknownConversation(): void
    {
        $agent = new MockAgent(['Hello' => self::makeStreamResult('Response')]);

        $streamPublisher = $this->createMock(ConversationEventPublisher::class);
        $streamPublisher->expects($this->never())->method('startAssistantStream');

        $runner = $this->buildRunner($agent, null, $streamPublisher);
        $runner->run(new UserMessage('Hello', 42));

        $agent->assertNotCalled();
    }

    public function testRunUsesExistingConversation(): void
    {
        $agent = new MockAgent(['Hello' => self::makeStreamResult('Response')]);

        $runner = $this->buildRunner($agent, self::makeConversation(7, self::makeUser(7)));
        $runner->run(new UserMessage('Hello', 7), self::makeUser(7));

        $this->addToAssertionCount(1);
    }

    public function testRunNeverEchoesUserMessage(): void
    {
        // The component persists the user message synchronously and echoes it itself.
        // The worker must never call publishUserMessage or publishTyping regardless of
        // whether this is the first exchange or a subsequent one.
        $agent = new MockAgent(['Hello' => self::makeStreamResult('Response')]);

        $streamPublisher = $this->createMock(ConversationEventPublisher::class);
        $streamPublisher->expects($this->never())->method('publishUserMessage');
        $streamPublisher->expects($this->never())->method('publishTyping');

        $runner = $this->buildRunner($agent, self::makeConversation(1, self::makeUser(1)), $streamPublisher);
        $runner->run(new UserMessage('Hello', 1), self::makeUser(1));
    }

    public function testRunDoesNotEchoUserMessageOnSubsequentMessage(): void
    {
        $agent = new MockAgent(['Hello' => self::makeStreamResult('Response')]);

        $streamPublisher = $this->createMock(ConversationEventPublisher::class);
        $streamPublisher->expects($this->never())->method('publishUserMessage');
        $streamPublisher->expects($this->never())->method('publishTyping');
        $streamPublisher->expects($this->once())->method('startAssistantStream');

        // Prior messages exist — the live component already echoed synchronously.
        $runner = $this->buildRunner($agent, self::makeConversation(1, self::makeUser(1), 'Titled'), $streamPublisher, null, 2);
        $runner->run(new UserMessage('Hello', 1), self::makeUser(1));
    }

    public function testRunPublishesErrorOnRateLimitException(): void
    {
        $rateLimitAgent = new MockAgent([
            'Hello' => static fn () => throw new \Symfony\AI\Platform\Exception\RateLimitExceededException(60),
        ]);

        $errors = [];
        $streamPublisher = $this->createStub(ConversationEventPublisher::class);
        $streamPublisher->method('publishError')
            ->willReturnCallback(static function (int $userId, int $conversationId, string $message) use (&$errors): void {
                $errors[] = $message;
            });

        $runner = $this->buildRunner($rateLimitAgent, self::makeConversation(1, self::makeUser(1)), $streamPublisher);
        $runner->run(new UserMessage('Hello', 1), self::makeUser(1));

        $this->assertNotEmpty($errors);
        $this->assertStringContainsString('overloaded', $errors[0]);
    }

    public function testRunPublishesErrorOnGenericException(): void
    {
        $genericErrorAgent = new MockAgent([
            'Hello' => static fn () => throw new \RuntimeException('Unexpected failure'),
        ]);

        $errors = [];
        $streamPublisher = $this->createStub(ConversationEventPublisher::class);
        $streamPublisher->method('publishError')
            ->willReturnCallback(static function (int $userId, int $conversationId, string $message) use (&$errors): void {
                $errors[] = $message;
            });

        $runner = $this->buildRunner($genericErrorAgent, self::makeConversation(1, self::makeUser(1)), $streamPublisher);
        $runner->run(new UserMessage('Hello', 1), self::makeUser(1));

        $this->assertNotEmpty($errors);
        $this->assertStringContainsString('error occurred', $errors[0]);
    }

    public function testRunRejectsMessageWithOwnershipMismatch(): void
    {
        $agent = new MockAgent();

        $owner = self::makeUser(10);
        $otherOwner = self::makeUser(99);
        $conversation = self::makeConversation(5, $otherOwner);

        $errors = [];
        $streamPublisher = $this->createMock(ConversationEventPublisher::class);
        $streamPublisher->expects($this->never())->method('startAssistantStream');
        $streamPublisher->method('publishError')
            ->willReturnCallback(static function (int $userId, int $conversationId, string $message) use (&$errors): void {
                $errors[] = $message;
            });

        $runner = $this->buildRunner($agent, $conversation, $streamPublisher);
        $runner->run(new UserMessage('Hello', 5), $owner);

        $this->assertNotEmpty($errors);
        $this->assertStringContainsString('Access denied', $errors[0]);
        $agent->assertNotCalled();
    }

    public function testRunDispatchesTitleGenerationOnFirstExchange(): void
    {
        $agent = new MockAgent(['Hello' => self::makeStreamResult('Response')]);

        $dispatched = [];
        // messageCount=1: the component just persisted the user message, making it the
        // only row. The worker sees count=1 => isFirstExchange=true => dispatches title.
        $runner = $this->buildRunner($agent, self::makeConversation(1, self::makeUser(1)), null, $this->capturingBus($dispatched), 1);
        $runner->run(new UserMessage('Hello', 1), self::makeUser(1));

        $types = array_map(static fn (object $m): string => $m::class, $dispatched);
        $this->assertContains(GenerateConversationTitle::class, $types);
    }

    public function testATemporaryConversationGetsNoGeneratedTitle(): void
    {
        $agent = new MockAgent(['Hello' => self::makeStreamResult('Response')]);

        $dispatched = [];
        $conversation = self::makeConversation(1, self::makeUser(1))->setTemporary(true);
        $runner = $this->buildRunner($agent, $conversation, null, $this->capturingBus($dispatched), 1);
        $runner->run(new UserMessage('Hello', 1), self::makeUser(1));

        $types = array_map(static fn (object $m): string => $m::class, $dispatched);
        $this->assertNotContains(GenerateConversationTitle::class, $types);
    }

    public function testRunDoesNotDispatchTitleGenerationOnSubsequentMessage(): void
    {
        $agent = new MockAgent(['Hello' => self::makeStreamResult('Response')]);

        $dispatched = [];
        // nonErrorAssistantCount=1: a prior successful assistant response exists → not first exchange.
        $runner = $this->buildRunner($agent, self::makeConversation(1, self::makeUser(1), 'Titled'), null, $this->capturingBus($dispatched), 2, 1);
        $runner->run(new UserMessage('Hello', 1), self::makeUser(1));

        $types = array_map(static fn (object $m): string => $m::class, $dispatched);
        $this->assertNotContains(GenerateConversationTitle::class, $types);
    }

    public function testRunDispatchesNoMemoryMessages(): void
    {
        // Memory is no longer built per message: the runner must dispatch nothing but
        // the title generation (and only on the first exchange).
        $agent = new MockAgent(['Hello' => self::makeStreamResult('Response')]);

        $dispatched = [];
        // messageCount=1 simulates the first exchange (user message just persisted).
        $runner = $this->buildRunner($agent, self::makeConversation(3, self::makeUser(3)), null, $this->capturingBus($dispatched), 1);
        $runner->run(new UserMessage('Hello', 3), self::makeUser(3));

        $types = array_map(static fn (object $m): string => $m::class, $dispatched);
        $this->assertSame([GenerateConversationTitle::class], $types);
    }
}

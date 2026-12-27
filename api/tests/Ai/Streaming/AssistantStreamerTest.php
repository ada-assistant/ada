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

namespace App\Tests\Ai\Streaming;

use App\Ai\AgentFactory;
use App\Ai\Citation\CitationRegistry;
use App\Ai\ConversationErrorRecorder;
use App\Ai\Debug\PromptFingerprint;
use App\Ai\Debug\PromptFingerprintCollector;
use App\Ai\Debug\PromptFingerprintStore;
use App\Ai\History\ToolRounds;
use App\Ai\Streaming\AssistantStreamer;
use App\Ai\Streaming\ChatCancellation;
use App\Ai\Streaming\EmptyAnswerRescuer;
use App\Ai\Streaming\RunningTurnStore;
use App\Ai\Streaming\TurnStepCollector;
use App\Ai\Tier\ConfiguredTiers;
use App\Ai\Tier\Tier;
use App\Entity\Conversation;
use App\Enum\PrivacyLevel;
use App\Mercure\ConversationEventPublisher;
use App\Mercure\UserEventPublisher;
use App\Messenger\ChatTurnLock;
use App\Repository\ConversationRepository;
use App\Tests\Double\RecordingLogger;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\AI\Agent\AgentInterface;
use Symfony\AI\Agent\Exception\MaxIterationsExceededException;
use Symfony\AI\Agent\Execution\Execution;
use Symfony\AI\Agent\Execution\Update\Progress;
use Symfony\AI\Agent\Execution\Update\Result as UpdateResult;
use Symfony\AI\Agent\Toolbox\Source\Source;
use Symfony\AI\Agent\Toolbox\Source\SourceCollection;
use Symfony\AI\Platform\Exception\ExceedContextSizeException;
use Symfony\AI\Platform\Exception\IncompleteStreamException;
use Symfony\AI\Platform\Exception\MaxOutputTokensException;
use Symfony\AI\Platform\FinishReason\FinishReason;
use Symfony\AI\Platform\FinishReason\FinishReasonCase;
use Symfony\AI\Platform\Message\Message;
use Symfony\AI\Platform\Message\MessageBag;
use Symfony\AI\Platform\Message\UserMessage;
use Symfony\AI\Platform\Result\Stream\Delta\TextDelta;
use Symfony\AI\Platform\Result\Stream\Delta\ThinkingComplete;
use Symfony\AI\Platform\Result\Stream\Delta\ThinkingDelta;
use Symfony\AI\Platform\Result\Stream\Delta\ToolCallStart;
use Symfony\AI\Platform\Result\TextResult;
use Symfony\AI\Platform\Result\ToolCall;
use Symfony\AI\Platform\Result\ToolCallResult;
use Symfony\AI\Platform\TokenUsage\TokenUsage;
use Symfony\AI\Platform\TokenUsage\TokenUsageAggregation;
use Symfony\AI\Platform\TokenUsage\TokenUsageInterface;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpClient\Exception\TransportException;

/**
 * Unit tests for the reasoning-channel handling and the user-initiated cancellation added
 * to AssistantStreamer.
 */
final class AssistantStreamerTest extends TestCase
{
    /**
     * @param array<string, mixed> $overrides
     *
     * @return array{platform: string, model: string, options: array<string, mixed>, reasoning: array<string, array{label: string, description: string, options: array<string, mixed>, is_internal: bool, is_default: bool}>|null, privacy: string, label: string, description: string, quota_multiplier: float, is_default: bool, inline_memory: bool, vision: bool}
     */
    private static function tierRow(array $overrides = []): array
    {
        return array_merge([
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
        ], $overrides);
    }

    private static function makeConversation(int $id): Conversation
    {
        $conversation = new Conversation();
        (new \ReflectionProperty(Conversation::class, 'id'))->setValue($conversation, $id);

        return $conversation;
    }

    private static function agentYielding(object ...$deltas): AgentInterface
    {
        return new class(...$deltas) implements AgentInterface {
            /** @var list<object> */
            private array $deltas;

            public function __construct(object ...$deltas)
            {
                $this->deltas = $deltas;
            }

            public function call(string|MessageBag|UserMessage $input, array $options = []): Execution
            {
                return new Execution(function (): \Generator {
                    foreach ($this->deltas as $delta) {
                        yield new Progress('delta', 'Received a streamed delta.', $delta);
                    }

                    yield new UpdateResult(new TextResult(''));
                }, true);
            }

            public function getName(): string
            {
                return 'fake';
            }
        };
    }

    /**
     * A generator wrapped in an AgentInterface whose $onSecondDelta callback runs as a
     * side effect right before the second delta is handed to the loop — used to simulate
     * the user clicking "Stop" mid-stream (there is no real concurrency in a PHP generator,
     * so the flag must be flipped from inside the yielded sequence itself).
     */
    private static function agentYieldingWithSideEffect(\Closure $onSecondDelta, object ...$deltas): AgentInterface
    {
        return new class($onSecondDelta, ...$deltas) implements AgentInterface {
            /** @var list<object> */
            private array $deltas;

            public function __construct(private readonly \Closure $onSecondDelta, object ...$deltas)
            {
                $this->deltas = $deltas;
            }

            public function call(string|MessageBag|UserMessage $input, array $options = []): Execution
            {
                $onSecondDelta = $this->onSecondDelta;
                $deltas = $this->deltas;

                return new Execution(static function () use ($deltas, $onSecondDelta): \Generator {
                    yield new Progress('delta', 'Received a streamed delta.', $deltas[0]);
                    $onSecondDelta();
                    foreach (\array_slice($deltas, 1) as $delta) {
                        yield new Progress('delta', 'Received a streamed delta.', $delta);
                    }

                    yield new UpdateResult(new TextResult(''));
                }, true);
            }

            public function getName(): string
            {
                return 'fake';
            }
        };
    }

    /**
     * The round processor records the fingerprint from inside the agent call (the platform seam);
     * a fake agent stands in for it here. The store already holds the previous turn's, with a
     * different `# Memory` section — the turn must say so, by name.
     */
    public function testAChangedPromptPrefixIsReportedByNamingWhatMoved(): void
    {
        $previous = new PromptFingerprint(['System' => 'same', 'Memory' => 'old'], 'tools', ['a'], 'head');
        $current = new PromptFingerprint(['System' => 'same', 'Memory' => 'new'], 'tools', ['a'], 'head');

        $cache = new ArrayAdapter();
        (new PromptFingerprintStore($cache))->compareAndRemember(1, $previous);

        $collector = new PromptFingerprintCollector();
        $agent = new class($collector, $current) implements AgentInterface {
            public function __construct(private readonly PromptFingerprintCollector $collector, private readonly PromptFingerprint $current)
            {
            }

            public function call(string|MessageBag|UserMessage $input, array $options = []): Execution
            {
                $collector = $this->collector;
                $current = $this->current;

                return new Execution(static function () use ($collector, $current): \Generator {
                    $collector->record($current);
                    yield new Progress('delta', 'Received a streamed delta.', new TextDelta('Hello'));
                    yield new UpdateResult(new TextResult(''));
                }, true);
            }

            public function getName(): string
            {
                return 'fake';
            }
        };

        $logger = new class extends AbstractLogger {
            /** @var list<array{level: mixed, message: string, context: array<string, mixed>}> */
            public array $records = [];

            public function log($level, string|\Stringable $message, array $context = []): void
            {
                $this->records[] = ['level' => $level, 'message' => (string) $message, 'context' => $context];
            }
        };

        [$streamer] = $this->buildStreamer($agent, fingerprints: $collector, fingerprintCache: $cache, logger: $logger);
        $streamer->stream(self::makeConversation(1), 1, new MessageBag(Message::ofUser('Hi')), '1-0');

        $warnings = array_values(array_filter($logger->records, static fn (array $r): bool => 'Prompt prefix changed since the previous turn.' === $r['message']));
        self::assertCount(1, $warnings);
        self::assertSame(['Memory'], $warnings[0]['context']['changed']);

        $finished = array_values(array_filter($logger->records, static fn (array $r): bool => 'Assistant turn finished.' === $r['message']));
        self::assertSame($current->summary(), $finished[0]['context']['prefix_fingerprint']);
        // the collector was drained, and the store now holds the current fingerprint
        self::assertFalse($collector->has());
        self::assertSame([], (new PromptFingerprintStore($cache))->compareAndRemember(1, $current));
    }

    /**
     * @return array{0: AssistantStreamer, 1: Stub&ConversationEventPublisher, 2: ChatCancellation}
     */
    private function buildStreamer(
        AgentInterface $agent,
        float $cancelCheckInterval = 0.0,
        ?ChatCancellation $cancellation = null,
        ?ConfiguredTiers $configuredTiers = null,
        int $maxOutputTokens = 4096,
        ?PromptFingerprintCollector $fingerprints = null,
        ?ArrayAdapter $fingerprintCache = null,
        ?LoggerInterface $logger = null,
        ?TurnStepCollector $steps = null,
        ?CitationRegistry $citations = null,
        ?EmptyAnswerRescuer $rescuer = null,
        ?ChatTurnLock $turnLock = null,
        ?RunningTurnStore $runningTurns = null,
    ): array {
        $agentFactory = $this->createStub(AgentFactory::class);
        $agentFactory->method('agentFor')->willReturn($agent);

        $streamPublisher = $this->createStub(ConversationEventPublisher::class);

        $errorRecorder = new ConversationErrorRecorder($this->createStub(EntityManagerInterface::class), $this->createStub(ConversationRepository::class), new NullLogger(), $streamPublisher, $this->createStub(UserEventPublisher::class));
        $cancellation ??= new ChatCancellation(new ArrayAdapter());

        $streamer = new AssistantStreamer(
            $agentFactory,
            $streamPublisher,
            $configuredTiers ?? new ConfiguredTiers(['fast' => self::tierRow()]),
            $errorRecorder,
            $cancellation,
            $fingerprints ?? new PromptFingerprintCollector(),
            new PromptFingerprintStore($fingerprintCache ?? new ArrayAdapter()),
            $steps ?? new TurnStepCollector(new MockClock()),
            $runningTurns ?? new RunningTurnStore(new ArrayAdapter()),
            $citations ?? new CitationRegistry(),
            $rescuer ?? $this->createStub(EmptyAnswerRescuer::class),
            $turnLock ?? $this->createStub(ChatTurnLock::class),
            $logger ?? new NullLogger(),
            0.08,
            $maxOutputTokens,
            $cancelCheckInterval,
        );

        return [$streamer, $streamPublisher, $cancellation];
    }

    /**
     * Yields $deltas then throws — a stream cut short mid-flight.
     */
    private static function agentYieldingThenThrowing(\Throwable $error, object ...$deltas): AgentInterface
    {
        return new class($error, ...$deltas) implements AgentInterface {
            /** @var list<object> */
            private array $deltas;

            public function __construct(private readonly \Throwable $error, object ...$deltas)
            {
                $this->deltas = $deltas;
            }

            public function call(string|MessageBag|UserMessage $input, array $options = []): Execution
            {
                $deltas = $this->deltas;
                $error = $this->error;

                return new Execution(static function () use ($deltas, $error): \Generator {
                    foreach ($deltas as $delta) {
                        yield new Progress('delta', 'Received a streamed delta.', $delta);
                    }

                    throw $error;
                }, true);
            }

            public function getName(): string
            {
                return 'fake';
            }
        };
    }

    /**
     * First call yields $firstDeltas then throws; the replay yields $secondDeltas and completes.
     *
     * @param list<object> $firstDeltas
     * @param list<object> $secondDeltas
     */
    private static function agentFailingOnce(\Throwable $error, array $firstDeltas, array $secondDeltas): AgentInterface
    {
        return new class($error, $firstDeltas, $secondDeltas) implements AgentInterface {
            private int $calls = 0;

            /**
             * @param list<object> $firstDeltas
             * @param list<object> $secondDeltas
             */
            public function __construct(
                private readonly \Throwable $error,
                private readonly array $firstDeltas,
                private readonly array $secondDeltas,
            ) {
            }

            public function call(string|MessageBag|UserMessage $input, array $options = []): Execution
            {
                $isFirst = 0 === $this->calls++;
                $deltas = $isFirst ? $this->firstDeltas : $this->secondDeltas;
                $error = $isFirst ? $this->error : null;

                return new Execution(static function () use ($deltas, $error): \Generator {
                    foreach ($deltas as $delta) {
                        yield new Progress('delta', 'Received a streamed delta.', $delta);
                    }

                    if (null !== $error) {
                        throw $error;
                    }

                    yield new UpdateResult(new TextResult(''));
                }, true);
            }

            public function getName(): string
            {
                return 'fake';
            }
        };
    }

    /**
     * The vendor promotes finish_reason onto the result metadata out of band; a fake stream has
     * to seed it the same way for the truncation branches to be reachable.
     */
    private static function agentYieldingWithSources(\Closure $beforeResult, SourceCollection $sources, object ...$deltas): AgentInterface
    {
        return new class($beforeResult, $sources, ...$deltas) implements AgentInterface {
            /** @var list<object> */
            private array $deltas;

            public function __construct(private readonly \Closure $beforeResult, private readonly SourceCollection $sources, object ...$deltas)
            {
                $this->deltas = $deltas;
            }

            public function call(string|MessageBag|UserMessage $input, array $options = []): Execution
            {
                $deltas = $this->deltas;
                $beforeResult = $this->beforeResult;
                $sources = $this->sources;

                return new Execution(static function () use ($deltas, $beforeResult, $sources): \Generator {
                    foreach ($deltas as $delta) {
                        yield new Progress('delta', 'Received a streamed delta.', $delta);
                    }

                    $beforeResult();
                    $result = new TextResult('');
                    $result->getMetadata()->add('sources', $sources);

                    yield new UpdateResult($result);
                }, true);
            }

            public function getName(): string
            {
                return 'fake';
            }
        };
    }

    private static function agentYieldingWithFinishReason(FinishReasonCase $case, string $raw, object ...$deltas): AgentInterface
    {
        return new class($case, $raw, ...$deltas) implements AgentInterface {
            /** @var list<object> */
            private array $deltas;

            public function __construct(private readonly FinishReasonCase $case, private readonly string $raw, object ...$deltas)
            {
                $this->deltas = $deltas;
            }

            public function call(string|MessageBag|UserMessage $input, array $options = []): Execution
            {
                $deltas = $this->deltas;
                $case = $this->case;
                $raw = $this->raw;

                return new Execution(static function () use ($deltas, $case, $raw): \Generator {
                    foreach ($deltas as $delta) {
                        yield new Progress('delta', 'Received a streamed delta.', $delta);
                    }

                    $result = new TextResult('');
                    $result->getMetadata()->add('finish_reason', new FinishReason($case, $raw));

                    yield new UpdateResult($result);
                }, true);
            }

            public function getName(): string
            {
                return 'fake';
            }
        };
    }

    private static function agentYieldingWithUsage(TokenUsageInterface $usage, object ...$deltas): AgentInterface
    {
        return new class($usage, ...$deltas) implements AgentInterface {
            /** @var list<object> */
            private array $deltas;

            public function __construct(private readonly TokenUsageInterface $usage, object ...$deltas)
            {
                $this->deltas = $deltas;
            }

            public function call(string|MessageBag|UserMessage $input, array $options = []): Execution
            {
                $deltas = $this->deltas;
                $usage = $this->usage;

                return new Execution(static function () use ($deltas, $usage): \Generator {
                    foreach ($deltas as $delta) {
                        yield new Progress('delta', 'Received a streamed delta.', $delta);
                    }

                    $result = new TextResult('');
                    $result->getMetadata()->add('token_usage', $usage);

                    yield new UpdateResult($result);
                }, true);
            }

            public function getName(): string
            {
                return 'fake';
            }
        };
    }

    /**
     * @param array<string, mixed> $captured filled with the options the agent was called with
     */
    private static function agentCapturingOptions(array &$captured): AgentInterface
    {
        $capture = static function (array $options) use (&$captured): void {
            $captured = $options;
        };

        return new class($capture) implements AgentInterface {
            public function __construct(private readonly \Closure $capture)
            {
            }

            public function call(string|MessageBag|UserMessage $input, array $options = []): Execution
            {
                ($this->capture)($options);

                return new Execution(static function (): \Generator {
                    yield new Progress('delta', 'Received a streamed delta.', new TextDelta('ok'));
                    yield new UpdateResult(new TextResult('ok'));
                }, true);
            }

            public function getName(): string
            {
                return 'fake';
            }
        };
    }

    // -------------------------------------------------------------------------
    // Call options
    // -------------------------------------------------------------------------

    public function testStreamsWithUsageReportingAndAMaxTokensCap(): void
    {
        $captured = [];
        [$streamer] = $this->buildStreamer(self::agentCapturingOptions($captured), maxOutputTokens: 1000);

        $streamer->stream(self::makeConversation(1), 1, new MessageBag(Message::ofUser('Hi')), '1-0');

        self::assertTrue($captured['stream']);
        self::assertSame(1000, $captured['max_tokens']);
        self::assertSame(['include_usage' => true], $captured['stream_options']);
    }

    public function testEveryCallCarriesAStablePerConversationCacheKey(): void
    {
        $first = [];
        [$streamer] = $this->buildStreamer(self::agentCapturingOptions($first));
        $streamer->stream(self::makeConversation(1), 1, new MessageBag(Message::ofUser('Hi')), '1-0');
        $again = [];
        [$streamer] = $this->buildStreamer(self::agentCapturingOptions($again));
        $streamer->stream(self::makeConversation(1), 1, new MessageBag(Message::ofUser('Hi again')), '1-1');
        $other = [];
        [$streamer] = $this->buildStreamer(self::agentCapturingOptions($other));
        $streamer->stream(self::makeConversation(2), 1, new MessageBag(Message::ofUser('Hi')), '2-0');

        self::assertMatchesRegularExpression('/^ada-[A-Za-z0-9_-]{32}$/', $first['prompt_cache_key']);
        self::assertSame($first['prompt_cache_key'], $again['prompt_cache_key']);
        self::assertNotSame($first['prompt_cache_key'], $other['prompt_cache_key']);
    }

    /**
     * The one call site of Conversation::markExposure() — see its docblock for why this has to
     * ride the turn's own flush rather than a separate write.
     */
    public function testStreamMarksTheConversationsExposureFromTheResolvedTier(): void
    {
        $captured = [];
        $tiers = new ConfiguredTiers(['fast' => self::tierRow(['privacy' => 'public'])]);
        [$streamer] = $this->buildStreamer(self::agentCapturingOptions($captured), configuredTiers: $tiers);

        $conversation = self::makeConversation(1);
        self::assertSame(PrivacyLevel::PRIVATE, $conversation->getPrivacy());

        $streamer->stream($conversation, 1, new MessageBag(Message::ofUser('Hi')), '1-0');

        self::assertSame(PrivacyLevel::PUBLIC, $conversation->getPrivacy());
    }

    public function testModelOptionsArePassedThroughAndOverrideTheGlobalMaxTokens(): void
    {
        $captured = [];
        $tiers = new ConfiguredTiers(['fast' => self::tierRow([
            'options' => ['temperature' => 0.3, 'reasoning_effort' => 'high', 'max_tokens' => 512],
        ])]);
        [$streamer] = $this->buildStreamer(self::agentCapturingOptions($captured), configuredTiers: $tiers);

        $streamer->stream(self::makeConversation(1), 1, new MessageBag(Message::ofUser('Hi')), '1-0');

        self::assertSame(0.3, $captured['temperature']);
        self::assertSame('high', $captured['reasoning_effort']);
        self::assertSame(512, $captured['max_tokens']);
    }

    public function testIncludeUsageIsForcedEvenWhenAModelTriesToOverrideIt(): void
    {
        // quota metering depends on usage being reported in the stream
        $captured = [];
        $tiers = new ConfiguredTiers(['fast' => self::tierRow([
            'options' => ['stream_options' => ['include_usage' => false]],
        ])]);
        [$streamer] = $this->buildStreamer(self::agentCapturingOptions($captured), configuredTiers: $tiers);

        $streamer->stream(self::makeConversation(1), 1, new MessageBag(Message::ofUser('Hi')), '1-0');

        self::assertSame(['include_usage' => true], $captured['stream_options']);
    }

    public function testAnUnknownStoredTierUsesTheDefaultTiersOptions(): void
    {
        $captured = [];
        $tiers = new ConfiguredTiers(['fast' => self::tierRow(['options' => ['temperature' => 0.1]])]);
        [$streamer] = $this->buildStreamer(self::agentCapturingOptions($captured), configuredTiers: $tiers);

        $conversation = self::makeConversation(1);
        $conversation->setModel('gone');

        $streamer->stream($conversation, 1, new MessageBag(Message::ofUser('Hi')), '1-0');

        self::assertSame(0.1, $captured['temperature']);
    }

    // -------------------------------------------------------------------------
    // Reasoning modes
    // -------------------------------------------------------------------------

    /**
     * @param array<string, mixed> $options
     *
     * @return array{label: string, description: string, options: array<string, mixed>, is_internal: bool, is_default: bool}
     */
    private static function mode(array $options, bool $isInternal = false): array
    {
        return ['label' => 'Mode', 'description' => '', 'options' => $options, 'is_internal' => $isInternal, 'is_default' => false];
    }

    private static function reasoningTiers(): ConfiguredTiers
    {
        return new ConfiguredTiers(['fast' => self::tierRow([
            'options' => ['temperature' => 0.3, 'reasoning_effort' => 'stale'],
            'reasoning' => [
                'off' => self::mode(['reasoning_effort' => 'none'], true),
                'balanced' => self::mode(['reasoning_effort' => 'medium']),
                'deep' => self::mode(['reasoning_effort' => 'high']),
            ],
        ])]);
    }

    public function testNoStoredModeUsesTheFirstDeclaredOne(): void
    {
        $captured = [];
        [$streamer] = $this->buildStreamer(self::agentCapturingOptions($captured), configuredTiers: self::reasoningTiers());

        $streamer->stream(self::makeConversation(1), 1, new MessageBag(Message::ofUser('Hi')), '1-0');

        self::assertSame('none', $captured['reasoning_effort']);
    }

    public function testTheSelectedModesPayloadWinsOverTheModelsBaseOptions(): void
    {
        $captured = [];
        [$streamer] = $this->buildStreamer(self::agentCapturingOptions($captured), configuredTiers: self::reasoningTiers());

        $conversation = self::makeConversation(1);
        $conversation->setReasoning('deep');

        $streamer->stream($conversation, 1, new MessageBag(Message::ofUser('Hi')), '1-0');

        self::assertSame('high', $captured['reasoning_effort']);
        // the rest of the model's options still apply
        self::assertSame(0.3, $captured['temperature']);
    }

    public function testAnyDeclaredModeIsReachable(): void
    {
        $captured = [];
        [$streamer] = $this->buildStreamer(self::agentCapturingOptions($captured), configuredTiers: self::reasoningTiers());

        $conversation = self::makeConversation(1);
        $conversation->setReasoning('balanced');

        $streamer->stream($conversation, 1, new MessageBag(Message::ofUser('Hi')), '1-0');

        self::assertSame('medium', $captured['reasoning_effort']);
    }

    public function testAModeTheModelNoLongerDeclaresFallsBackToTheDefault(): void
    {
        $captured = [];
        [$streamer] = $this->buildStreamer(self::agentCapturingOptions($captured), configuredTiers: self::reasoningTiers());

        $conversation = self::makeConversation(1);
        $conversation->setReasoning('gone');

        $streamer->stream($conversation, 1, new MessageBag(Message::ofUser('Hi')), '1-0');

        self::assertSame('none', $captured['reasoning_effort']);
    }

    public function testTheStoredModeIsIgnoredOnATierThatDeclaresNoReasoning(): void
    {
        // a mode stored while another tier was selected must not leak into the request
        $captured = [];
        $tiers = new ConfiguredTiers(['fast' => self::tierRow(['options' => ['temperature' => 0.3]])]);
        [$streamer] = $this->buildStreamer(self::agentCapturingOptions($captured), configuredTiers: $tiers);

        $conversation = self::makeConversation(1);
        $conversation->setReasoning('deep');

        $streamer->stream($conversation, 1, new MessageBag(Message::ofUser('Hi')), '1-0');

        self::assertArrayNotHasKey('reasoning_effort', $captured);
    }

    public function testIncludeUsageStaysForcedOnTopOfAReasoningPayload(): void
    {
        $captured = [];
        $tiers = new ConfiguredTiers(['fast' => self::tierRow([
            'reasoning' => ['noisy' => self::mode(['stream_options' => ['include_usage' => false]], true)],
        ])]);
        [$streamer] = $this->buildStreamer(self::agentCapturingOptions($captured), configuredTiers: $tiers);

        $streamer->stream(self::makeConversation(1), 1, new MessageBag(Message::ofUser('Hi')), '1-0');

        self::assertSame(['include_usage' => true], $captured['stream_options']);
    }

    // -------------------------------------------------------------------------
    // Transport failure: replay, and partial answers worth keeping
    // -------------------------------------------------------------------------

    public function testATransportErrorAfterReasoningOnlyProgressIsStillReplayed(): void
    {
        // nothing of the reasoning was ever rendered, so replaying cannot duplicate anything
        $agent = self::agentFailingOnce(
            new TransportException('Idle timeout reached'),
            [new ThinkingDelta('Thinking hard…')],
            [new TextDelta('Second attempt answer.')],
        );

        [$streamer] = $this->buildStreamer($agent);

        $result = $streamer->stream(self::makeConversation(1), 1, new MessageBag(Message::ofUser('Hi')), '1-0');

        self::assertNotNull($result);
        self::assertSame('Second attempt answer.', $result->text);
    }

    public function testATransportErrorAfterVisibleTextIsNotReplayed(): void
    {
        $agent = self::agentFailingOnce(
            new TransportException('Idle timeout reached'),
            [new TextDelta('Already on screen.')],
            [new TextDelta('Would duplicate.')],
        );

        $errors = [];
        [$streamer, $streamPublisher] = $this->buildStreamer($agent);
        $streamPublisher->method('publishError')->willReturnCallback(
            static function (int $userId, int $conversationId, string $message) use (&$errors): void {
                $errors[] = $message;
            },
        );

        $result = $streamer->stream(self::makeConversation(1), 1, new MessageBag(Message::ofUser('Hi')), '1-0');

        self::assertNull($result);
        self::assertNotEmpty($errors);
    }

    public function testAnIncompleteStreamKeepsTheTextItAlreadyProduced(): void
    {
        // the provider dropped the connection before its terminal event; the answer is complete
        // enough to keep instead of being thrown away by the generic catch
        [$streamer] = $this->buildStreamer(self::agentYieldingThenThrowing(
            new IncompleteStreamException('Completions stream ended before a finish reason was received.'),
            new TextDelta('A complete enough answer.'),
        ));

        $result = $streamer->stream(self::makeConversation(1), 1, new MessageBag(Message::ofUser('Hi')), '1-0');

        self::assertNotNull($result);
        self::assertSame('A complete enough answer.', $result->text);
        self::assertNull($result->finishReason);
    }

    public function testAnAnswerCutAtItsOutputCapKeepsTheTextItAlreadyProduced(): void
    {
        // a native bridge raises the cap as an exception, where the generic one finishes on "length"
        [$streamer] = $this->buildStreamer(self::agentYieldingThenThrowing(
            new MaxOutputTokensException('Anthropic truncated the response after reaching the output token limit.'),
            new TextDelta('The first half of a long answer'),
        ));

        $result = $streamer->stream(self::makeConversation(1), 1, new MessageBag(Message::ofUser('Hi')), '1-0');

        self::assertNotNull($result);
        self::assertSame('The first half of a long answer', $result->text);
    }

    /**
     * @param class-string<\Throwable> $exception
     */
    #[DataProvider('provideLimitsNoRetryGetsPast')]
    public function testALimitOfTheModelIsSaidAsWhatItIs(string $exception, string $expected): void
    {
        $errors = [];
        $agent = self::agentFailingOnce(new $exception('refused'), [], [new TextDelta('never asked')]);
        [$streamer, $streamPublisher] = $this->buildStreamer($agent);
        $streamPublisher->method('publishError')->willReturnCallback(
            static function (int $userId, int $conversationId, string $message) use (&$errors): void {
                $errors[] = $message;
            },
        );

        self::assertNull($streamer->stream(self::makeConversation(1), 1, new MessageBag(Message::ofUser('Hi')), '1-0'));
        // told once, and not replayed: the same request would end the same way
        self::assertCount(1, $errors);
        self::assertStringContainsString($expected, $errors[0]);
    }

    /**
     * @return iterable<string, array{class-string<\Throwable>, string}>
     */
    public static function provideLimitsNoRetryGetsPast(): iterable
    {
        yield 'output cap spent on reasoning' => [MaxOutputTokensException::class, 'length limit'];
        yield 'context window exceeded' => [ExceedContextSizeException::class, 'too long for the model'];
    }

    public function testAnIncompleteStreamWithNothingToKeepIsReplayed(): void
    {
        $agent = self::agentFailingOnce(
            new IncompleteStreamException('Completions stream ended before a finish reason was received.'),
            [],
            [new TextDelta('Second attempt answer.')],
        );

        [$streamer] = $this->buildStreamer($agent);

        $result = $streamer->stream(self::makeConversation(1), 1, new MessageBag(Message::ofUser('Hi')), '1-0');

        self::assertNotNull($result);
        self::assertSame('Second attempt answer.', $result->text);
    }

    public function testAMalformedStreamChunkWithNothingToKeepIsReplayed(): void
    {
        $agent = self::agentFailingOnce(
            new \JsonException('Syntax error'),
            [],
            [new TextDelta('Second attempt answer.')],
        );

        [$streamer] = $this->buildStreamer($agent);

        $result = $streamer->stream(self::makeConversation(1), 1, new MessageBag(Message::ofUser('Hi')), '1-0');

        self::assertNotNull($result);
        self::assertSame('Second attempt answer.', $result->text);
    }

    public function testAMalformedStreamChunkKeepsTheTextItAlreadyProduced(): void
    {
        [$streamer] = $this->buildStreamer(self::agentYieldingThenThrowing(
            new \JsonException('Syntax error'),
            new TextDelta('A complete enough answer.'),
        ));

        $result = $streamer->stream(self::makeConversation(1), 1, new MessageBag(Message::ofUser('Hi')), '1-0');

        self::assertNotNull($result);
        self::assertSame('A complete enough answer.', $result->text);
        self::assertNull($result->finishReason);
    }

    // -------------------------------------------------------------------------
    // Reasoning channel
    // -------------------------------------------------------------------------

    // the Runner appends each round to the bag it is called with: the result carries them for the next turns
    public function testTheToolRoundsOfTheTurnComeBackWithItsResult(): void
    {
        $agent = new class implements AgentInterface {
            public function call(string|MessageBag|UserMessage $input, array $options = []): Execution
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
        [$streamer] = $this->buildStreamer($agent);
        $messages = new MessageBag(Message::ofUser('Read https://example.org'));

        $result = $streamer->stream(self::makeConversation(1), 1, $messages, 's1');

        self::assertNotNull($result);
        self::assertSame([[
            'calls' => [['id' => 'call_1', 'name' => 'web_fetch', 'arguments' => ['url' => 'https://example.org']]],
            'results' => [['id' => 'call_1', 'content' => 'The page.']],
        ]], $result->toolRounds);
        self::assertSame($result->toolRounds, $result->withText('Other.')->toolRounds);
        // the bag the caller keeps is not the one the turn wrote in
        self::assertCount(1, $messages->getMessages());
    }

    public function testEachStretchOfThinkingIsAStepBetweenTheToolCalls(): void
    {
        $steps = new TurnStepCollector(new MockClock());
        [$streamer] = $this->buildStreamer(self::agentYielding(
            new ThinkingDelta('Which city?'),
            new ToolCallStart('call_1', 'weather'),
            new ThinkingDelta('It will rain.'),
            new TextDelta('Take an umbrella.'),
        ), steps: $steps);

        $result = $streamer->stream(self::makeConversation(1), 1, new MessageBag(), 's1');

        self::assertNotNull($result);
        self::assertSame(['reasoning', 'reasoning'], array_column($result->steps, 'tool'));
        self::assertNotContains(null, array_column($result->steps, 'ended_at'));
        self::assertStringNotContainsString('umbrella', json_encode($result->steps, \JSON_THROW_ON_ERROR));
        self::assertStringNotContainsString('rain', json_encode($result->steps, \JSON_THROW_ON_ERROR));
    }

    public function testInlineThinkTagsAreAStepToo(): void
    {
        [$streamer] = $this->buildStreamer(self::agentYielding(new TextDelta('<think>Hmm.</think>'), new TextDelta('Hello.')));

        $result = $streamer->stream(self::makeConversation(1), 1, new MessageBag(), 's1');

        self::assertSame(['reasoning'], array_column($result->steps ?? [], 'tool'));
    }

    public function testABlockThatNeverStreamedIsAStepOnce(): void
    {
        [$streamer] = $this->buildStreamer(self::agentYielding(new ThinkingComplete('All at once.'), new TextDelta('Hello.')));

        $result = $streamer->stream(self::makeConversation(1), 1, new MessageBag(), 's1');

        self::assertSame(['reasoning'], array_column($result->steps ?? [], 'tool'));
    }

    public function testAClientThatReloadsWhileTheModelThinksFindsTheStep(): void
    {
        $runningTurns = new RunningTurnStore(new ArrayAdapter());
        $seen = null;
        [$streamer] = $this->buildStreamer(self::agentYieldingWithSideEffect(
            static function () use ($runningTurns, &$seen): void {
                $seen = $runningTurns->get(1);
            },
            new ThinkingDelta('Hmm.'),
            new ThinkingDelta(' Still.'),
        ), runningTurns: $runningTurns);

        $streamer->stream(self::makeConversation(1), 1, new MessageBag(), 's1');

        self::assertNotNull($seen);
        self::assertSame('s1', $seen['stream_id']);
        self::assertSame(['reasoning'], array_column($seen['steps'], 'tool'));
        self::assertNull($seen['steps'][0]['ended_at']);
    }

    public function testAccumulatesReasoningSeparatelyFromContent(): void
    {
        [$streamer] = $this->buildStreamer(self::agentYielding(
            new ThinkingDelta('Let me think… '),
            new ThinkingDelta('done.'),
            new TextDelta('Final answer.'),
        ));

        $result = $streamer->stream(self::makeConversation(1), 1, new MessageBag(Message::ofUser('Hi')), '1-0');

        self::assertNotNull($result);
        self::assertSame('Final answer.', $result->text);
        self::assertSame('Let me think… done.', $result->reasoning);
    }

    public function testThinkingCompleteBackfillsReasoningWhenNoDeltasStreamed(): void
    {
        [$streamer] = $this->buildStreamer(self::agentYielding(
            new ThinkingComplete('Full reasoning block.'),
            new TextDelta('Answer.'),
        ));

        $result = $streamer->stream(self::makeConversation(1), 1, new MessageBag(Message::ofUser('Hi')), '1-0');

        self::assertNotNull($result);
        self::assertSame('Full reasoning block.', $result->reasoning);
    }

    public function testThinkingCompleteDoesNotDuplicateAlreadyStreamedReasoning(): void
    {
        [$streamer] = $this->buildStreamer(self::agentYielding(
            new ThinkingDelta('Partial. '),
            new ThinkingComplete('Partial. '),
            new TextDelta('Answer.'),
        ));

        $result = $streamer->stream(self::makeConversation(1), 1, new MessageBag(Message::ofUser('Hi')), '1-0');

        self::assertNotNull($result);
        self::assertSame('Partial. ', $result->reasoning);
    }

    public function testRecoversAnswerLeakedInsideReasoningAfterEndThoughtMarker(): void
    {
        // real, observed Scaleway gemma-4-26b-a4b-it failure: the SSE stream never switches
        // from reasoning_content to content — the whole answer stays inside the reasoning
        // stream, glued right after this literal marker, with no separating whitespace.
        [$streamer] = $this->buildStreamer(self::agentYielding(
            new ThinkingDelta('The user said "Bonjour". I will reply in French.'),
            new ThinkingDelta('end_thoughtBonjour ! Comment puis-je vous aider aujourd\'hui ?'),
        ));

        $result = $streamer->stream(self::makeConversation(1), 1, new MessageBag(Message::ofUser('Bonjour')), '1-0');

        self::assertNotNull($result);
        self::assertSame('Bonjour ! Comment puis-je vous aider aujourd\'hui ?', $result->text);
        self::assertSame('The user said "Bonjour". I will reply in French.', $result->reasoning);
    }

    public function testRecoversLeakedAnswerAfterAThinkClosingTag(): void
    {
        [$streamer] = $this->buildStreamer(self::agentYielding(
            new ThinkingDelta('Reasoning trace.</think>The recovered answer.'),
        ));

        $result = $streamer->stream(self::makeConversation(1), 1, new MessageBag(Message::ofUser('Hi')), '1-0');

        self::assertNotNull($result);
        self::assertSame('The recovered answer.', $result->text);
        self::assertSame('Reasoning trace.', $result->reasoning);
    }

    public function testDoesNotRecoverWhenMarkerHasNothingMeaningfulAfterIt(): void
    {
        [$streamer] = $this->buildStreamer(self::agentYielding(
            new ThinkingDelta('Reasoning only, marker but no real answer follows.end_thought   '),
        ));

        $result = $streamer->stream(self::makeConversation(1), 1, new MessageBag(Message::ofUser('Hi')), '1-0');

        self::assertNotNull($result);
        self::assertSame('', $result->text);
        self::assertSame('Reasoning only, marker but no real answer follows.end_thought   ', $result->reasoning);
    }

    public function testATurnThatRanToolsThenWroteNothingIsRescuedWithoutTools(): void
    {
        $rescuer = $this->createMock(EmptyAnswerRescuer::class);
        $rescuer->expects(self::once())->method('rescue')->willReturn('The synthesis.');

        [$streamer, $streamPublisher] = $this->buildStreamer(self::agentYielding(new ToolCallStart('call_1', 'web_fetch')), rescuer: $rescuer);

        $finalText = null;
        $streamPublisher->method('updateAssistantStream')->willReturnCallback(
            static function (int $userId, int $conversationId, string $streamId, string $text, bool $isFinal = false) use (&$finalText): void {
                if ($isFinal) {
                    $finalText = $text;
                }
            },
        );

        $result = $streamer->stream(self::makeConversation(1), 1, new MessageBag(Message::ofUser('Hi')), '1-0');

        self::assertNotNull($result);
        self::assertSame('The synthesis.', $result->text);
        self::assertSame('The synthesis.', $finalText);
    }

    public function testTheRescueReplaysTheBagTheAgentFilled(): void
    {
        $agent = new class implements AgentInterface {
            public function call(string|MessageBag|UserMessage $input, array $options = []): Execution
            {
                \assert($input instanceof MessageBag);

                return new Execution(static function () use ($input): \Generator {
                    $input->prepend(Message::forSystem('The system prompt.'));
                    $input->add(Message::ofAssistant('Calling a tool.'));
                    yield new Progress('delta', 'Received a streamed delta.', new ToolCallStart('call_1', 'web_fetch'));
                    yield new UpdateResult(new TextResult(''));
                }, true);
            }

            public function getName(): string
            {
                return 'fake';
            }
        };

        $replayed = null;
        $rescuer = $this->createMock(EmptyAnswerRescuer::class);
        $rescuer->expects(self::once())->method('rescue')->willReturnCallback(
            static function (Tier $tier, MessageBag $transcript) use (&$replayed): string {
                $replayed = $transcript;

                return 'The synthesis.';
            },
        );

        [$streamer] = $this->buildStreamer($agent, rescuer: $rescuer);
        $streamer->stream(self::makeConversation(1), 1, new MessageBag(Message::ofUser('Hi')), '1-0');

        self::assertNotNull($replayed);
        self::assertSame('The system prompt.', $replayed->getSystemMessage()?->getContent());
        self::assertCount(3, $replayed->getMessages());
    }

    public function testATurnWithoutToolsIsNotRescued(): void
    {
        $rescuer = $this->createMock(EmptyAnswerRescuer::class);
        $rescuer->expects(self::never())->method('rescue');

        [$streamer] = $this->buildStreamer(self::agentYielding(new ThinkingDelta('Only a trace.')), rescuer: $rescuer);

        $result = $streamer->stream(self::makeConversation(1), 1, new MessageBag(Message::ofUser('Hi')), '1-0');

        self::assertSame('', $result?->text);
    }

    public function testACancelledTurnIsNotRescued(): void
    {
        $rescuer = $this->createMock(EmptyAnswerRescuer::class);
        $rescuer->expects(self::never())->method('rescue');

        $cancellation = new ChatCancellation(new ArrayAdapter());
        [$streamer] = $this->buildStreamer(
            self::agentYieldingWithSideEffect(static fn () => $cancellation->request(1), new ToolCallStart('call_1', 'web_fetch'), new ToolCallStart('call_2', 'web_fetch')),
            cancellation: $cancellation,
            rescuer: $rescuer,
        );

        $streamer->stream(self::makeConversation(1), 1, new MessageBag(Message::ofUser('Hi')), '1-0');
    }

    public function testReasoningOnlyTurnIsNotDropped(): void
    {
        // the gemma-4 failure mode: the model puts everything in `reasoning` and never
        // emits visible content — the bubble must be kept (finalized), not removed.
        [$streamer, $streamPublisher] = $this->buildStreamer(self::agentYielding(
            new ThinkingDelta('Reasoning only, no visible answer.'),
        ));

        $removed = 0;
        $streamPublisher->method('removeAssistantStream')->willReturnCallback(
            static function () use (&$removed): void {
                ++$removed;
            },
        );

        $finalCalls = [];
        $streamPublisher->method('updateAssistantStream')->willReturnCallback(
            static function (int $userId, int $conversationId, string $streamId, string $text, bool $isFinal = false, ?string $toolName = null, array $sources = [], bool $hasReasoning = false, ?string $reasoningFallback = null) use (&$finalCalls): void {
                if ($isFinal) {
                    $finalCalls[] = ['text' => $text, 'hasReasoning' => $hasReasoning, 'fallback' => $reasoningFallback];
                }
            },
        );

        $result = $streamer->stream(self::makeConversation(1), 1, new MessageBag(Message::ofUser('Hi')), '1-0');

        self::assertNotNull($result);
        self::assertSame('', $result->text);
        self::assertSame('Reasoning only, no visible answer.', $result->reasoning);
        self::assertSame(0, $removed, 'the bubble must not be removed — the reasoning-only turn must be kept');
        self::assertCount(1, $finalCalls);
        self::assertTrue($finalCalls[0]['hasReasoning']);
        // no finish_reason on this stream: the generic note, not the budget-exhausted one
        self::assertNull($finalCalls[0]['fallback']);
    }

    public function testAReasoningOnlyTurnTruncatedByMaxTokensGetsTheBudgetNote(): void
    {
        [$streamer, $streamPublisher] = $this->buildStreamer(self::agentYieldingWithFinishReason(
            FinishReasonCase::LENGTH,
            'length',
            new ThinkingDelta('Thinking until the budget runs out…'),
        ));

        $fallbacks = [];
        $streamPublisher->method('updateAssistantStream')->willReturnCallback(
            static function (int $userId, int $conversationId, string $streamId, string $text, bool $isFinal = false, ?string $toolName = null, array $sources = [], bool $hasReasoning = false, ?string $reasoningFallback = null) use (&$fallbacks): void {
                if ($isFinal) {
                    $fallbacks[] = $reasoningFallback;
                }
            },
        );

        $result = $streamer->stream(self::makeConversation(1), 1, new MessageBag(Message::ofUser('Hi')), '1-0');

        self::assertNotNull($result);
        self::assertSame('length', $result->finishReason);
        self::assertSame(['length'], $fallbacks);
    }

    public function testAReasoningOnlyTurnAlwaysOpensABubbleSoTheTypingIndicatorGoesAway(): void
    {
        // a lone ThinkingComplete never opens one on its own; without this the indicator would
        // stay on screen forever
        [$streamer, $streamPublisher] = $this->buildStreamer(self::agentYielding(
            new ThinkingComplete('One single block, no deltas.'),
        ));

        $starts = 0;
        $streamPublisher->method('startAssistantStream')->willReturnCallback(
            static function () use (&$starts): void {
                ++$starts;
            },
        );

        $result = $streamer->stream(self::makeConversation(1), 1, new MessageBag(Message::ofUser('Hi')), '1-0');

        self::assertNotNull($result);
        self::assertSame(1, $starts);
    }

    public function testTheBubbleOpensWithTheTierAndReasoningMode(): void
    {
        [$streamer, $streamPublisher] = $this->buildStreamer(self::agentYielding(new TextDelta('Hi.')));

        $seen = [];
        $streamPublisher->method('startAssistantStream')->willReturnCallback(
            static function (int $u, int $c, string $s, string $content, ?string $tool, bool $r, ?string $model, ?string $mode) use (&$seen): void {
                $seen = [$model, $mode];
            },
        );

        $result = $streamer->stream(self::makeConversation(1), 1, new MessageBag(Message::ofUser('Hi')), '1-0');

        self::assertNotNull($result);
        self::assertSame('fast', $result->tierName);
        self::assertSame([$result->tierName, $result->reasoningMode], $seen);
    }

    public function testTheFinalFrameCarriesTheTurnTotalsAndTheLastRequestsSize(): void
    {
        $usage = new TokenUsageAggregation([
            new TokenUsage(promptTokens: 1000, completionTokens: 50, cachedTokens: 0),
            new TokenUsageAggregation([new TokenUsage(promptTokens: 1200, completionTokens: 30, cachedTokens: 900)]),
            new TokenUsage(promptTokens: 1500, completionTokens: 100, cachedTokens: 1200),
        ]);
        [$streamer, $streamPublisher] = $this->buildStreamer(self::agentYieldingWithUsage($usage, new TextDelta('Done.')));

        $finalUsage = null;
        $streamPublisher->method('updateAssistantStream')->willReturnCallback(
            static function (int $u, int $c, string $s, string $text, bool $final, ?string $tool, array $sources, bool $r, ?string $fallback, ?array $steps, ?array $usage) use (&$finalUsage): void {
                if ($final) {
                    $finalUsage = $usage;
                }
            },
        );

        $result = $streamer->stream(self::makeConversation(1), 1, new MessageBag(Message::ofUser('Hi')), '1-0');

        self::assertNotNull($result);
        self::assertSame(1600, $result->contextTokens);
        self::assertSame(3700 + 180, $result->promptTokens + $result->completionTokens);
        self::assertSame(['prompt_tokens' => 3700, 'completion_tokens' => 180, 'cached_tokens' => $result->cachedTokens, 'context_tokens' => 1600], $finalUsage);
    }

    public function testASingleRoundsContextSizeIsItsOwnPromptPlusCompletion(): void
    {
        [$streamer] = $this->buildStreamer(self::agentYieldingWithUsage(new TokenUsage(promptTokens: 800, completionTokens: 20), new TextDelta('Hi.')));

        $result = $streamer->stream(self::makeConversation(1), 1, new MessageBag(Message::ofUser('Hi')), '1-0');

        self::assertSame(820, $result?->contextTokens);
    }

    public function testATurnWithoutReportedUsageHasNoContextSizeAndNoUsageInItsFinalFrame(): void
    {
        [$streamer, $streamPublisher] = $this->buildStreamer(self::agentYielding(new TextDelta('Hi.')));

        $finalUsage = 'untouched';
        $streamPublisher->method('updateAssistantStream')->willReturnCallback(
            static function (int $u, int $c, string $s, string $text, bool $final, ?string $tool, array $sources, bool $r, ?string $fallback, ?array $steps, ?array $usage) use (&$finalUsage): void {
                if ($final) {
                    $finalUsage = $usage;
                }
            },
        );

        $result = $streamer->stream(self::makeConversation(1), 1, new MessageBag(Message::ofUser('Hi')), '1-0');

        self::assertSame(0, $result?->contextTokens);
        self::assertNull($finalUsage);
    }

    public function testTheTurnsToolCallsAndDurationEndUpInTheResultAndTheFinalFrame(): void
    {
        $steps = new TurnStepCollector(new MockClock());
        [$streamer, $streamPublisher] = $this->buildStreamer(
            self::agentYieldingWithSideEffect(
                static function () use ($steps): void {
                    $steps->open('web_search', '“ada”');
                    $steps->close(true);
                },
                new TextDelta('Let me look. '),
                new TextDelta('Done.'),
            ),
            steps: $steps,
        );

        $finalSteps = null;
        $streamPublisher->method('updateAssistantStream')->willReturnCallback(
            static function (int $u, int $c, string $s, string $text, bool $final, ?string $tool, array $sources, bool $r, ?string $fallback, ?array $steps) use (&$finalSteps): void {
                if ($final) {
                    $finalSteps = $steps;
                }
            },
        );

        $result = $streamer->stream(self::makeConversation(1), 1, new MessageBag(Message::ofUser('Hi')), '1-0');

        self::assertNotNull($result);
        self::assertSame(['web_search'], array_column($result->steps, 'tool'));
        self::assertSame($result->steps, $finalSteps);
        self::assertNotNull($result->durationMs);
        self::assertGreaterThanOrEqual(0, $result->durationMs);
    }

    public function testSourcesAreOrderedByTheirCitationNumberAndCarryTheirHost(): void
    {
        $citations = new CitationRegistry();
        $sources = new SourceCollection([
            new Source('Weather', 'https://api.open-meteo.com/v1/forecast', ''),
            new Source('B', 'https://www.b.example/page', 'second'),
            new Source('A', 'https://a.example/1', 'first'),
            new Source('A again', 'https://a.example/1', 'dup'),
        ]);
        [$streamer, $streamPublisher] = $this->buildStreamer(
            self::agentYieldingWithSources(
                static function () use ($citations): void {
                    $citations->register('https://a.example/1');
                    $citations->register('https://www.b.example/page');
                },
                $sources,
                new TextDelta('Answer [1][2].'),
            ),
            citations: $citations,
        );

        $published = null;
        $streamPublisher->method('updateAssistantStream')->willReturnCallback(
            static function (int $u, int $c, string $s, string $text, bool $final, ?string $tool, array $sources) use (&$published): void {
                if ($final) {
                    $published = $sources;
                }
            },
        );

        $result = $streamer->stream(self::makeConversation(1), 1, new MessageBag(Message::ofUser('Hi')), '1-0');

        self::assertNotNull($result);
        self::assertSame([1, 2], array_column($result->sources, 'index'));
        self::assertSame(['https://a.example/1', 'https://www.b.example/page'], array_column($result->sources, 'reference'));
        self::assertSame(['a.example', 'b.example'], array_column($result->sources, 'host'));
        self::assertSame($result->sources, $published);
    }

    public function testAnAnswerMayCiteWhatAReplayedRoundReadAndANewSourceIsNumberedAfterIt(): void
    {
        $citations = new CitationRegistry();
        $replayed = ToolRounds::toMessages(
            [['calls' => [['id' => 'c1', 'name' => 'web_fetch', 'arguments' => []]], 'results' => [['id' => 'c1', 'content' => '{"ref":"[1]"}']]]],
            [['index' => 1, 'reference' => 'https://old.example/page', 'name' => 'Old', 'host' => 'old.example']],
        );
        $number = null;
        [$streamer] = $this->buildStreamer(
            self::agentYieldingWithSources(
                static function () use ($citations, &$number): void {
                    $number = $citations->register('https://new.example/1');
                },
                new SourceCollection([new Source('New', 'https://new.example/1', 'fresh')]),
                new TextDelta('Both [1][2].'),
            ),
            citations: $citations,
        );

        $result = $streamer->stream(self::makeConversation(1), 1, new MessageBag(Message::ofUser('First'), ...$replayed, ...[Message::ofAssistant('Read [1].'), Message::ofUser('Again')]), '1-0');

        self::assertNotNull($result);
        self::assertSame(2, $number);
        self::assertSame(['https://old.example/page', 'https://new.example/1'], array_column($result->sources, 'reference'));
        self::assertSame([['index' => 2, 'reference' => 'https://new.example/1', 'name' => 'New', 'host' => 'new.example']], $result->toolSources);
        self::assertSame($result->toolSources, $result->withText('Other.')->toolSources);
    }

    public function testASourceTheAnswerDoesNotCiteIsLeftOut(): void
    {
        $citations = new CitationRegistry();
        $sources = new SourceCollection([
            new Source('A', 'https://a.example/1', 'first'),
            new Source('B', 'https://b.example/2', 'second'),
        ]);
        [$streamer] = $this->buildStreamer(
            self::agentYieldingWithSources(
                static function () use ($citations): void {
                    $citations->register('https://a.example/1');
                    $citations->register('https://b.example/2');
                },
                $sources,
                new TextDelta('Only the second [2].'),
            ),
            citations: $citations,
        );

        $result = $streamer->stream(self::makeConversation(1), 1, new MessageBag(Message::ofUser('Hi')), '1-0');

        self::assertNotNull($result);
        self::assertSame([2], array_column($result->sources, 'index'));
    }

    public function testTheReasoningIndicatorIsPublishedOncePerStretch(): void
    {
        // the indicator animates in CSS: re-publishing it per delta only costs Mercure frames
        [$streamer, $streamPublisher] = $this->buildStreamer(self::agentYielding(
            new ThinkingDelta('a'),
            new ThinkingDelta('b'),
            new ThinkingDelta('c'),
            new TextDelta('Answer.'),
        ));

        $reasoningPublishes = 0;
        $count = static function (?string $toolName) use (&$reasoningPublishes): void {
            if ('reasoning' === $toolName) {
                ++$reasoningPublishes;
            }
        };
        $streamPublisher->method('startAssistantStream')->willReturnCallback(
            static function (int $userId, int $conversationId, string $streamId, string $content = '', ?string $toolName = null) use ($count): void {
                $count($toolName);
            },
        );
        $streamPublisher->method('updateAssistantStream')->willReturnCallback(
            static function (int $userId, int $conversationId, string $streamId, string $text, bool $isFinal = false, ?string $toolName = null) use ($count): void {
                $count($toolName);
            },
        );

        $streamer->stream(self::makeConversation(1), 1, new MessageBag(Message::ofUser('Hi')), '1-0');

        self::assertSame(1, $reasoningPublishes);
    }

    public function testThinkingCompleteNeverBlanksTheBubble(): void
    {
        // it used to publish with toolName=null while the content was still empty, wiping the
        // "reasoning" indicator for nothing
        [$streamer, $streamPublisher] = $this->buildStreamer(self::agentYielding(
            new ThinkingDelta('a'),
            new ThinkingComplete('a'),
            new TextDelta('Answer.'),
        ));

        $blanked = 0;
        $streamPublisher->method('updateAssistantStream')->willReturnCallback(
            static function (int $userId, int $conversationId, string $streamId, string $text, bool $isFinal = false, ?string $toolName = null) use (&$blanked): void {
                if (!$isFinal && null === $toolName && '' === $text) {
                    ++$blanked;
                }
            },
        );

        $streamer->stream(self::makeConversation(1), 1, new MessageBag(Message::ofUser('Hi')), '1-0');

        self::assertSame(0, $blanked);
    }

    public function testRecoversLeakedAnswerAfterABracketedEndThoughtMarker(): void
    {
        // the bare 'end_thought' marker used to match first and leave its own '>' in the answer
        [$streamer] = $this->buildStreamer(self::agentYielding(
            new ThinkingDelta('Reasoning trace.<end_thought>The recovered answer.'),
        ));

        $result = $streamer->stream(self::makeConversation(1), 1, new MessageBag(Message::ofUser('Hi')), '1-0');

        self::assertNotNull($result);
        self::assertSame('The recovered answer.', $result->text);
        self::assertSame('Reasoning trace.', $result->reasoning);
    }

    // -------------------------------------------------------------------------
    // Inline <think> tags (vLLM/Ollama put the trace in `content`, not in the SSE
    // reasoning field, so the vendor parser hands it over as plain text)
    // -------------------------------------------------------------------------

    public function testInlineThinkTagsAreRoutedToReasoning(): void
    {
        [$streamer] = $this->buildStreamer(self::agentYielding(
            new TextDelta('<think>hidden '),
            new TextDelta('trace</think>Visible answer.'),
        ));

        $result = $streamer->stream(self::makeConversation(1), 1, new MessageBag(Message::ofUser('Hi')), '1-0');

        self::assertNotNull($result);
        self::assertSame('Visible answer.', $result->text);
        self::assertSame('hidden trace', $result->reasoning);
    }

    public function testInlineThinkTagsAreNeverPublishedAsText(): void
    {
        [$streamer, $streamPublisher] = $this->buildStreamer(self::agentYielding(
            new TextDelta('<think>hidden trace</think>'),
            new TextDelta('Visible answer.'),
        ));

        $publishedTexts = [];
        $capture = static function (string $text) use (&$publishedTexts): void {
            $publishedTexts[] = $text;
        };
        $streamPublisher->method('startAssistantStream')->willReturnCallback(
            static function (int $userId, int $conversationId, string $streamId, string $content = '') use ($capture): void {
                $capture($content);
            },
        );
        $streamPublisher->method('updateAssistantStream')->willReturnCallback(
            static function (int $userId, int $conversationId, string $streamId, string $text) use ($capture): void {
                $capture($text);
            },
        );

        $streamer->stream(self::makeConversation(1), 1, new MessageBag(Message::ofUser('Hi')), '1-0');

        foreach ($publishedTexts as $text) {
            self::assertStringNotContainsString('hidden', $text);
            self::assertStringNotContainsString('<think>', $text);
        }
    }

    public function testAnUnterminatedInlineThinkBlockIsKeptAsReasoningNotAsTheAnswer(): void
    {
        [$streamer] = $this->buildStreamer(self::agentYielding(
            new TextDelta('<think>I never finish'),
        ));

        $result = $streamer->stream(self::makeConversation(1), 1, new MessageBag(Message::ofUser('Hi')), '1-0');

        self::assertNotNull($result);
        self::assertSame('', $result->text);
        self::assertSame('I never finish', $result->reasoning);
    }

    public function testTheThinkFilterIsReArmedAfterEachToolCall(): void
    {
        // every tool round re-enters Agent::call(), so the next completion can reopen its own block
        [$streamer] = $this->buildStreamer(self::agentYielding(
            new TextDelta('<think>first</think>Checking.'),
            new ToolCallStart('id-1', 'weather'),
            new TextDelta('<think>second</think>Done.'),
        ));

        $result = $streamer->stream(self::makeConversation(1), 1, new MessageBag(Message::ofUser('Hi')), '1-0');

        self::assertNotNull($result);
        self::assertSame('Done.', $result->text);
        self::assertSame(['Checking.'], $result->preambles);
        self::assertSame('firstsecond', $result->reasoning);
    }

    public function testAPlainAnswerIsNotHeldBackByTheFilter(): void
    {
        [$streamer, $streamPublisher] = $this->buildStreamer(self::agentYielding(new TextDelta('Hello')));

        $firstPublished = null;
        $streamPublisher->method('startAssistantStream')->willReturnCallback(
            static function (int $userId, int $conversationId, string $streamId, string $content = '') use (&$firstPublished): void {
                $firstPublished ??= $content;
            },
        );

        $streamer->stream(self::makeConversation(1), 1, new MessageBag(Message::ofUser('Hi')), '1-0');

        self::assertSame('Hello', $firstPublished);
    }

    // -------------------------------------------------------------------------
    // Turn segmentation at tool-call boundaries
    // -------------------------------------------------------------------------

    public function testSplitsPreambleTextFromTheFinalAnswerAtEachToolCall(): void
    {
        [$streamer] = $this->buildStreamer(self::agentYielding(
            new TextDelta('Je vais regarder.'),
            new ToolCallStart('id-1', 'weather'),
            new TextDelta('Voici la météo.'),
        ));

        $result = $streamer->stream(self::makeConversation(1), 1, new MessageBag(Message::ofUser('Hi')), '1-0');

        self::assertNotNull($result);
        self::assertSame('Voici la météo.', $result->text);
        self::assertSame(['Je vais regarder.'], $result->preambles);
    }

    public function testConsecutiveToolCallStartsShareASinglePreambleSegment(): void
    {
        // parallel tool calls in the same turn emit back-to-back ToolCallStart deltas
        [$streamer] = $this->buildStreamer(self::agentYielding(
            new TextDelta('Checking two things.'),
            new ToolCallStart('id-1', 'a'),
            new ToolCallStart('id-2', 'b'),
            new TextDelta('Done.'),
        ));

        $result = $streamer->stream(self::makeConversation(1), 1, new MessageBag(Message::ofUser('Hi')), '1-0');

        self::assertNotNull($result);
        self::assertSame('Done.', $result->text);
        self::assertSame(['Checking two things.'], $result->preambles);
    }

    public function testEachToolCallTurnKeepsItsOwnPreamble(): void
    {
        [$streamer] = $this->buildStreamer(self::agentYielding(
            new TextDelta('One.'),
            new ToolCallStart('id-1', 'a'),
            new TextDelta('Two.'),
            new ToolCallStart('id-2', 'b'),
            new TextDelta('Three.'),
        ));

        $result = $streamer->stream(self::makeConversation(1), 1, new MessageBag(Message::ofUser('Hi')), '1-0');

        self::assertNotNull($result);
        self::assertSame('Three.', $result->text);
        self::assertSame(['One.', 'Two.'], $result->preambles);
    }

    public function testTurnEndingOnAToolCallLeavesNoFinalTextButKeepsThePreamble(): void
    {
        [$streamer] = $this->buildStreamer(self::agentYielding(
            new TextDelta('Let me check the weather.'),
            new ToolCallStart('id-1', 'weather'),
        ));

        $result = $streamer->stream(self::makeConversation(1), 1, new MessageBag(Message::ofUser('Hi')), '1-0');

        self::assertNotNull($result);
        self::assertSame('', $result->text);
        self::assertSame(['Let me check the weather.'], $result->preambles);
    }

    public function testTextWithoutAnyToolCallHasNoPreamble(): void
    {
        [$streamer] = $this->buildStreamer(self::agentYielding(new TextDelta('Just an answer.')));

        $result = $streamer->stream(self::makeConversation(1), 1, new MessageBag(Message::ofUser('Hi')), '1-0');

        self::assertNotNull($result);
        self::assertSame('Just an answer.', $result->text);
        self::assertSame([], $result->preambles);
    }

    // -------------------------------------------------------------------------
    // Tool-call limit (the configuration's advanced.max_tool_calls, enforced by ai-agent 0.13's
    // Execution\Runner itself — including in streaming — as MaxIterationsExceededException)
    // -------------------------------------------------------------------------

    public function testAToolCallLimitHitAfterSomeTextKeepsTheAccumulatedTextInsteadOfErroring(): void
    {
        [$streamer] = $this->buildStreamer(self::agentYieldingThenThrowing(
            new MaxIterationsExceededException(10),
            new TextDelta('Here is what I found so far.'),
        ));

        $result = $streamer->stream(self::makeConversation(1), 1, new MessageBag(Message::ofUser('Hi')), '1-0');

        self::assertNotNull($result);
        self::assertSame('Here is what I found so far.', $result->text);
    }

    public function testAToolCallLimitHitWithNothingAccumulatedShowsTheErrorBubble(): void
    {
        $errors = [];
        [$streamer, $streamPublisher] = $this->buildStreamer(self::agentYieldingThenThrowing(
            new MaxIterationsExceededException(10),
        ));
        $streamPublisher->method('publishError')->willReturnCallback(
            static function (int $userId, int $conversationId, string $message) use (&$errors): void {
                $errors[] = $message;
            },
        );

        $result = $streamer->stream(self::makeConversation(1), 1, new MessageBag(Message::ofUser('Hi')), '1-0');

        self::assertNull($result);
        self::assertNotEmpty($errors);
    }

    /**
     * The warning is the only trace of a turn that ends on the limit: it has to say what the
     * rounds were spent on.
     */
    public function testAToolCallLimitHitLogsWhichToolsTheTurnCalled(): void
    {
        $steps = new TurnStepCollector(new MockClock());
        $logger = new RecordingLogger();

        $agent = new class($steps) implements AgentInterface {
            public function __construct(private readonly TurnStepCollector $steps)
            {
            }

            public function call(string|MessageBag|UserMessage $input, array $options = []): Execution
            {
                $steps = $this->steps;

                return new Execution(static function () use ($steps): \Generator {
                    foreach (['system_datetime', 'rss_list_entries', 'rss_list_entries'] as $tool) {
                        $steps->open($tool, null);
                        $steps->close(true);
                    }

                    yield new Progress('noop', 'Nothing streamed.', new TextDelta(''));

                    throw new MaxIterationsExceededException(30);
                }, true);
            }

            public function getName(): string
            {
                return 'fake';
            }
        };

        [$streamer] = $this->buildStreamer($agent, logger: $logger, steps: $steps);

        self::assertNull($streamer->stream(self::makeConversation(1), 1, new MessageBag(Message::ofUser('Hi')), '1-0'));

        $record = array_values(array_filter($logger->records, static fn (array $r): bool => 'Agent tool-call loop exceeded max iterations.' === $r['message']))[0];
        self::assertSame(3, $record['context']['tool_calls']);
        self::assertSame(['system_datetime', 'rss_list_entries', 'rss_list_entries'], $record['context']['tools']);
    }

    public function testStayingUnderTheToolCallLimitRunsNormally(): void
    {
        [$streamer] = $this->buildStreamer(self::agentYielding(
            new TextDelta('a'),
            new ToolCallStart('id-1', 't1'),
            new TextDelta('final'),
        ));

        $result = $streamer->stream(self::makeConversation(1), 1, new MessageBag(Message::ofUser('Hi')), '1-0');

        self::assertNotNull($result);
        self::assertSame('final', $result->text);
        self::assertSame(['a'], $result->preambles);
    }

    // -------------------------------------------------------------------------
    // User-initiated cancellation
    // -------------------------------------------------------------------------

    public function testCancellationStopsStreamingAndKeepsThePartialText(): void
    {
        $conversationId = 1;
        $cancellation = new ChatCancellation(new ArrayAdapter());

        $agent = self::agentYieldingWithSideEffect(
            static function () use ($cancellation, $conversationId): void {
                // simulate the user clicking Stop after the first chunk has already streamed
                $cancellation->request($conversationId);
            },
            new TextDelta('First. '),
            new TextDelta('Second. '),
            new TextDelta('Third.'),
        );

        [$streamer, $streamPublisher] = $this->buildStreamer($agent, cancellation: $cancellation);

        $finalTexts = [];
        $streamPublisher->method('updateAssistantStream')->willReturnCallback(
            static function (int $userId, int $conversationId, string $streamId, string $text, bool $isFinal = false) use (&$finalTexts): void {
                if ($isFinal) {
                    $finalTexts[] = $text;
                }
            },
        );

        $result = $streamer->stream(self::makeConversation($conversationId), 1, new MessageBag(Message::ofUser('Hi')), '1-0');

        self::assertNotNull($result);
        self::assertSame('First. ', $result->text);
        self::assertContains('First. ', $finalTexts);
    }

    public function testTheTurnLockIsRefreshedWhileTheAnswerStreams(): void
    {
        $turnLock = $this->createMock(ChatTurnLock::class);
        $turnLock->expects(self::atLeastOnce())->method('refresh');

        $agent = self::agentYieldingWithSideEffect(static function (): void {}, new TextDelta('One. '), new TextDelta('Two.'));
        [$streamer] = $this->buildStreamer($agent, turnLock: $turnLock);

        $streamer->stream(self::makeConversation(1), 1, new MessageBag(Message::ofUser('Hi')), '1-0');
    }

    public function testCancellationAbortsTheAgentExecution(): void
    {
        $conversationId = 1;
        $cancellation = new ChatCancellation(new ArrayAdapter());

        $agent = new class(static fn () => $cancellation->request($conversationId)) implements AgentInterface {
            private ?Execution $execution = null;

            public function __construct(private readonly \Closure $stop)
            {
            }

            public function call(string|MessageBag|UserMessage $input, array $options = []): Execution
            {
                $stop = $this->stop;

                return $this->execution = new Execution(static function () use ($stop): \Generator {
                    yield new Progress('delta', 'Received a streamed delta.', new TextDelta('First. '));
                    $stop();
                    yield new Progress('delta', 'Received a streamed delta.', new TextDelta('Second.'));
                    yield new UpdateResult(new TextResult(''));
                }, true);
            }

            public function lastExecution(): Execution
            {
                return $this->execution ?? throw new \LogicException('The agent was never called.');
            }

            public function getName(): string
            {
                return 'fake';
            }
        };

        [$streamer] = $this->buildStreamer($agent, cancellation: $cancellation);

        $streamer->stream(self::makeConversation($conversationId), 1, new MessageBag(Message::ofUser('Hi')), '1-0');

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('canceled');
        $agent->lastExecution()->getResult();
    }

    public function testStaleCancellationFlagFromAnEarlierTurnDoesNotCancelThisOne(): void
    {
        $conversationId = 1;

        [$streamer, , $cancellation] = $this->buildStreamer(self::agentYielding(
            new TextDelta('First. '),
            new TextDelta('Second.'),
        ));

        // a flag left over from a crashed/finished earlier turn on the same conversation
        $cancellation->request($conversationId);

        $result = $streamer->stream(self::makeConversation($conversationId), 1, new MessageBag(Message::ofUser('Hi')), '1-0');

        self::assertNotNull($result);
        self::assertSame('First. Second.', $result->text);
    }
}

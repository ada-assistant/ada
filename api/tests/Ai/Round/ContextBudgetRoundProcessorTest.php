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

use App\Ai\Context\TokenEstimator;
use App\Ai\ConversationContext;
use App\Ai\Round\ContextBudgetRoundProcessor;
use App\Ai\Round\Round;
use App\Ai\Subagent\SubagentScope;
use App\Ai\Tier\ActiveTierResolver;
use App\Ai\Tier\ConfiguredTiers;
use App\Entity\Conversation;
use App\Tests\Double\RecordingLogger;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\AI\Platform\Message\AssistantMessage;
use Symfony\AI\Platform\Message\Content\Text;
use Symfony\AI\Platform\Message\Content\Thinking;
use Symfony\AI\Platform\Message\Message;
use Symfony\AI\Platform\Message\MessageBag;
use Symfony\AI\Platform\Message\Role;
use Symfony\AI\Platform\Message\ToolCallMessage;
use Symfony\AI\Platform\Message\UserMessage;
use Symfony\AI\Platform\Result\ToolCall;
use Symfony\AI\Platform\Tool\ExecutionReference;
use Symfony\AI\Platform\Tool\Tool;

final class ContextBudgetRoundProcessorTest extends TestCase
{
    private function makeProcessor(int $budget, int $keepRecent = 3, ?LoggerInterface $logger = null, int $maxOutputTokens = 4096): ContextBudgetRoundProcessor
    {
        return new ContextBudgetRoundProcessor(
            new TokenEstimator(),
            new ConversationContext(),
            $logger ?? new NullLogger(),
            $budget,
            $keepRecent,
            $maxOutputTokens,
        );
    }

    private function toolCallMessage(string $id, string $name, string $result): ToolCallMessage
    {
        return Message::ofToolCall(new ToolCall($id, $name, []), $result);
    }

    public function testBagUnderBudgetIsLeftUntouched(): void
    {
        $bag = new MessageBag(Message::forSystem('Base.'), new UserMessage(new Text('hi')));
        $round = new Round('gpt', $bag);

        $this->makeProcessor(1_000_000)->process($round);

        // Round has no setMessageBag(): the bag Round hands back is always the one it was built
        // with, by construction — see the next test for why that identity is load-bearing
        self::assertSame($bag, $round->getMessageBag());
    }

    /**
     * The processor must mutate the bag in place (MessageBag::replace()), never rebuild it —
     * Execution\Runner keeps its own reference to the exact instance it handed to
     * PlatformInterface::invoke() and appends to it across rounds, so an elision that only lands
     * on a *new* MessageBag would be invisible to it. Asserting through $bag itself, captured
     * before the Round even exists, is what pins that down: a `new MessageBag(...$messages)`
     * rebuild would leave $bag's own elidable message untouched while $round->getMessageBag()
     * (a different object) shows the elision.
     */
    public function testElisionIsVisibleThroughTheOriginalBagReference(): void
    {
        $bag = new MessageBag(
            Message::forSystem('Base.'),
            $this->toolCallMessage('1', 'web_fetch', str_repeat('x', 20_000)),
        );

        $round = new Round('gpt', $bag);
        $this->makeProcessor(100, keepRecent: 0)->process($round);

        $toolMessages = array_values(array_filter(
            $bag->getMessages(),
            static fn ($m) => $m instanceof ToolCallMessage,
        ));

        self::assertStringContainsString('dropped to stay within the context budget', (string) $toolMessages[0]->asText());
    }

    public function testDisabledWhenBudgetIsZero(): void
    {
        $bag = new MessageBag($this->toolCallMessage('1', 'web_fetch', str_repeat('a', 100_000)));
        $round = new Round('gpt', $bag);

        $this->makeProcessor(0)->process($round);

        self::assertSame($bag, $round->getMessageBag());
    }

    public function testOldestToolResultsAreElidedFirstAndRecentOnesSurvive(): void
    {
        $messages = [Message::forSystem('Base.')];
        for ($i = 1; $i <= 10; ++$i) {
            $messages[] = $this->toolCallMessage((string) $i, 'rss_list_entries', str_repeat('x', 20_000));
        }

        $round = new Round('gpt', new MessageBag(...$messages));

        // budget forces elision but 3 recent results must stay intact (keepRecent default 3)
        $this->makeProcessor(3_000, keepRecent: 3)->process($round);

        $toolMessages = array_values(array_filter(
            $round->getMessageBag()->getMessages(),
            static fn ($m) => $m instanceof ToolCallMessage,
        ));

        self::assertCount(10, $toolMessages);

        // oldest one was shrunk
        self::assertLessThan(20_000, mb_strlen((string) $toolMessages[0]->asText()));
        self::assertStringContainsString('dropped to stay within the context budget', (string) $toolMessages[0]->asText());

        // the last 3 (indexes 7, 8, 9) are untouched
        self::assertSame(20_000, mb_strlen((string) $toolMessages[7]->asText()));
        self::assertSame(20_000, mb_strlen((string) $toolMessages[8]->asText()));
        self::assertSame(20_000, mb_strlen((string) $toolMessages[9]->asText()));
    }

    public function testElisionStopsAsSoonAsTheBagFitsTheBudget(): void
    {
        $system = Message::forSystem('Base.');
        $msg1 = $this->toolCallMessage('1', 'web_fetch', str_repeat('x', 3_000));
        $msg2 = $this->toolCallMessage('2', 'web_fetch', str_repeat('y', 3_000));
        $msg3 = $this->toolCallMessage('3', 'web_fetch', 'recent, protected by keepRecent');

        $bag = new MessageBag($system, $msg1, $msg2, $msg3);

        // shrinking one 3000-char result to a ~250-char stub frees far more than 300 tokens, so
        // a budget set only 300 tokens below the true total must stop after eliding msg1 alone
        $totalBefore = (new TokenEstimator())->estimateBag($bag);
        $budget = $totalBefore - 300;

        $round = new Round('gpt', $bag);
        $this->makeProcessor($budget, keepRecent: 1, maxOutputTokens: 0)->process($round);

        $result = array_values(array_filter(
            $round->getMessageBag()->getMessages(),
            static fn ($m) => $m instanceof ToolCallMessage,
        ));

        self::assertStringContainsString('dropped to stay within the context budget', (string) $result[0]->asText());
        // msg2 was never touched: same object, still the full 3000-char result
        self::assertSame($msg2, $result[1]);
        self::assertSame($msg3, $result[2]);
    }

    /**
     * Trimmed to the budget itself, every later round would stub one more result and move the point
     * a provider's cache stops at: one pass makes room for the rounds that follow.
     */
    public function testOnceOverBudgetTheNextRoundsAreNotTrimmedAgain(): void
    {
        $messages = [Message::forSystem('Base.')];
        for ($i = 1; $i <= 10; ++$i) {
            $messages[] = $this->toolCallMessage((string) $i, 'web_fetch', str_repeat('x', 4_000));
        }
        $bag = new MessageBag(...$messages);

        $budget = (new TokenEstimator())->estimateBag($bag) - 1;
        $processor = $this->makeProcessor($budget, keepRecent: 0, maxOutputTokens: 0);
        $elided = static fn (): int => \count(array_filter(
            $bag->getMessages(),
            static fn ($m): bool => $m->getMetadata()->has('ada_context_elided'),
        ));

        $processor->process(new Round('gpt', $bag));
        $afterFirstPass = $elided();
        self::assertGreaterThan(1, $afterFirstPass, 'one stub would have met the budget; the pass goes further');

        $bag->add($this->toolCallMessage('11', 'web_fetch', str_repeat('x', 4_000)));
        $processor->process(new Round('gpt', $bag));

        self::assertSame($afterFirstPass, $elided());
    }

    public function testToolDefinitionsCountTowardTheBudget(): void
    {
        $toolCall = $this->toolCallMessage('1', 'web_fetch', str_repeat('x', 50));
        $baseBag = new MessageBag(Message::forSystem('Base.'), $toolCall);
        $budget = (new TokenEstimator())->estimateBag($baseBag) + 200;

        $withoutToolsRound = new Round('gpt', new MessageBag(Message::forSystem('Base.'), $this->toolCallMessage('1', 'web_fetch', str_repeat('x', 50))));
        $this->makeProcessor($budget, keepRecent: 0, maxOutputTokens: 0)->process($withoutToolsRound);

        $withoutToolsMessages = array_values(array_filter($withoutToolsRound->getMessageBag()->getMessages(), static fn ($m) => $m instanceof ToolCallMessage));
        self::assertSame(50, mb_strlen((string) $withoutToolsMessages[0]->asText()));

        $manyTools = array_map(
            static fn (int $i) => new Tool(new ExecutionReference('App\\Tool\\Fake'.$i), 'tool_'.$i, 'A fake tool for the test'),
            range(1, 50),
        );
        $withToolsRound = new Round('gpt', new MessageBag(Message::forSystem('Base.'), $this->toolCallMessage('1', 'web_fetch', str_repeat('x', 50))), ['tools' => $manyTools]);
        // 50 tools * TOOL_DEFINITION_TOKENS (120) = 6000, far above the 200-token headroom
        $this->makeProcessor($budget, keepRecent: 0, maxOutputTokens: 0)->process($withToolsRound);

        $withToolsMessages = array_values(array_filter($withToolsRound->getMessageBag()->getMessages(), static fn ($m) => $m instanceof ToolCallMessage));
        self::assertStringContainsString('dropped to stay within the context budget', (string) $withToolsMessages[0]->asText());
    }

    public function testMessageCountOrderAndToolCallIdsAreUnchanged(): void
    {
        $messages = [Message::forSystem('Base.'), new UserMessage(new Text('hi'))];
        for ($i = 1; $i <= 5; ++$i) {
            $messages[] = $this->toolCallMessage((string) $i, 'web_fetch', str_repeat('x', 20_000));
        }

        $round = new Round('gpt', new MessageBag(...$messages));
        $originalRoles = array_map(static fn ($m) => $m->getRole(), $messages);
        $originalIds = array_map(
            static fn ($m) => $m instanceof ToolCallMessage ? $m->getToolCall()->getId() : null,
            $messages,
        );

        $this->makeProcessor(2_000, keepRecent: 1)->process($round);

        $result = $round->getMessageBag()->getMessages();

        self::assertCount(\count($messages), $result);
        self::assertSame($originalRoles, array_map(static fn ($m) => $m->getRole(), $result));
        self::assertSame(
            $originalIds,
            array_map(static fn ($m) => $m instanceof ToolCallMessage ? $m->getToolCall()->getId() : null, $result),
        );
    }

    public function testUserAndAssistantAndSystemMessagesAreNeverTouched(): void
    {
        $system = Message::forSystem(str_repeat('s', 50_000));
        $user = new UserMessage(new Text(str_repeat('u', 50_000)));

        $round = new Round('gpt', new MessageBag(
            $system,
            $user,
            $this->toolCallMessage('1', 'web_fetch', str_repeat('x', 50_000)),
        ));

        $this->makeProcessor(500, keepRecent: 0)->process($round);

        $result = $round->getMessageBag()->getMessages();

        self::assertSame(Role::System, $result[0]->getRole());
        self::assertSame($system->getContent(), $result[0]->getContent());
        self::assertSame(Role::User, $result[1]->getRole());
        self::assertSame($user, $result[1]);
    }

    public function testProcessorIsIdempotentOnASecondPass(): void
    {
        $messages = [Message::forSystem('Base.')];
        for ($i = 1; $i <= 5; ++$i) {
            $messages[] = $this->toolCallMessage((string) $i, 'web_fetch', str_repeat('x', 20_000));
        }

        $round = new Round('gpt', new MessageBag(...$messages));
        $processor = $this->makeProcessor(2_000, keepRecent: 1);

        $processor->process($round);
        $firstPassTexts = array_map(
            static fn ($m) => $m instanceof ToolCallMessage ? $m->asText() : null,
            $round->getMessageBag()->getMessages(),
        );

        $processor->process($round);
        $secondPassTexts = array_map(
            static fn ($m) => $m instanceof ToolCallMessage ? $m->asText() : null,
            $round->getMessageBag()->getMessages(),
        );

        self::assertSame($firstPassTexts, $secondPassTexts);
    }

    public function testLogsAnErrorWhenTheBudgetCannotBeMetEvenAfterElidingEverything(): void
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())->method('error')->with(
            $this->stringContains('still exceeded'),
            $this->anything(),
        );
        $logger->expects($this->never())->method('warning');

        // a single tool result, protected by keepRecent=1: nothing is elidable
        $round = new Round('gpt', new MessageBag(
            Message::forSystem('Base.'),
            $this->toolCallMessage('1', 'web_fetch', str_repeat('x', 100_000)),
        ));

        $this->makeProcessor(10, keepRecent: 1, logger: $logger)->process($round);
    }

    public function testLogsAWarningWhenElisionBringsTheBagBackUnderBudget(): void
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())->method('warning')->with(
            $this->stringContains('elided'),
            $this->anything(),
        );
        $logger->expects($this->never())->method('error');

        $messages = [Message::forSystem('Base.')];
        for ($i = 1; $i <= 5; ++$i) {
            $messages[] = $this->toolCallMessage((string) $i, 'web_fetch', str_repeat('x', 20_000));
        }
        $bag = new MessageBag(...$messages);

        // margin (1000 tokens) is far smaller than what shrinking a single 20k-char result
        // frees (~6.5k tokens), so eliding just the oldest message must already bring the bag
        // back under budget — this is the "warning", not "error", branch
        $budget = (new TokenEstimator())->estimateBag($bag) - 1_000;

        $round = new Round('gpt', $bag);
        $this->makeProcessor($budget, keepRecent: 1, logger: $logger, maxOutputTokens: 0)->process($round);
    }

    /**
     * The trace is replayed to the provider on every round and nothing later reads it: it is the
     * cheapest thing to drop, and the data the turn is reading must outlive it.
     */
    public function testAnOlderReasoningTraceIsDroppedBeforeAnyToolResult(): void
    {
        $first = $this->toolCallMessage('1', 'web_fetch', str_repeat('r', 3_000));
        $second = $this->toolCallMessage('2', 'web_fetch', str_repeat('r', 3_000));
        $bag = new MessageBag(
            Message::forSystem('Base.'),
            new AssistantMessage(new Thinking(str_repeat('t', 30_000)), new ToolCall('1', 'web_fetch', [])),
            $first,
            new AssistantMessage(new Thinking(str_repeat('t', 30_000)), new ToolCall('2', 'web_fetch', [])),
            $second,
        );

        // one 30k-char trace is ~10k tokens: dropping the first one alone is enough
        $budget = (new TokenEstimator())->estimateBag($bag) - 5_000;

        $this->makeProcessor($budget, keepRecent: 0, maxOutputTokens: 0)->process(new Round('gpt', $bag));

        [, $older, $firstResult, $latest, $secondResult] = $bag->getMessages();

        self::assertInstanceOf(AssistantMessage::class, $older);
        self::assertFalse($older->hasThinking());
        self::assertTrue($older->hasToolCalls(), 'the tool call the result answers must stay');
        self::assertInstanceOf(AssistantMessage::class, $latest);
        self::assertTrue($latest->hasThinking(), 'the latest round keeps its reasoning');
        self::assertSame($first, $firstResult);
        self::assertSame($second, $secondResult);
    }

    public function testATurnCarryingSignedReasoningIsSentWhole(): void
    {
        $result = $this->toolCallMessage('1', 'web_fetch', str_repeat('r', 30_000));
        $bag = new MessageBag(
            Message::forSystem('Base.'),
            new AssistantMessage(new Thinking(str_repeat('t', 30_000), 'signature'), new ToolCall('1', 'web_fetch', [])),
            $result,
            new AssistantMessage(new Thinking('Next.', 'signature'), new ToolCall('2', 'web_fetch', [])),
            $this->toolCallMessage('2', 'web_fetch', 'short'),
        );
        $before = $bag->getMessages();
        $logger = new RecordingLogger();

        $this->makeProcessor(1_000, keepRecent: 0, logger: $logger, maxOutputTokens: 0)->process(new Round('claude', $bag));

        // the provider would refuse a history whose signed reasoning no longer matches it
        self::assertSame($before, $bag->getMessages());
        self::assertStringContainsString('signed reasoning', $logger->dump());
    }

    public function testAnAssistantMessageMadeOfReasoningAloneIsLeftWhole(): void
    {
        $alone = new AssistantMessage(new Thinking(str_repeat('t', 30_000)));
        $bag = new MessageBag(
            Message::forSystem('Base.'),
            $alone,
            new AssistantMessage(new Thinking('last'), new ToolCall('1', 'web_fetch', [])),
        );

        $this->makeProcessor(100, keepRecent: 0, maxOutputTokens: 0)->process(new Round('gpt', $bag));

        self::assertSame($alone, $bag->getMessages()[1]);
    }

    public function testResultsAreElidedWhenDroppingReasoningIsNotEnough(): void
    {
        $result = $this->toolCallMessage('1', 'web_fetch', str_repeat('x', 30_000));
        $bag = new MessageBag(
            Message::forSystem('Base.'),
            new AssistantMessage(new Thinking('short'), new ToolCall('1', 'web_fetch', [])),
            $result,
            new AssistantMessage(new Thinking('short'), new ToolCall('2', 'web_fetch', [])),
            $this->toolCallMessage('2', 'web_fetch', 'ok'),
        );

        $this->makeProcessor(500, keepRecent: 1, maxOutputTokens: 0)->process(new Round('gpt', $bag));

        $elided = $bag->getMessages()[2];
        self::assertInstanceOf(ToolCallMessage::class, $elided);
        self::assertStringContainsString('dropped to stay within the context budget', (string) $elided->asText());
    }

    public function testTheOutputTokensOfThisRequestAreWhatGetsReserved(): void
    {
        $bag = new MessageBag(Message::forSystem('Base.'), $this->toolCallMessage('1', 'web_fetch', str_repeat('x', 6_000)));
        $budget = (new TokenEstimator())->estimateBag($bag) + 3_000;

        // the global ceiling (8192) alone would blow the budget; this request only asks for 1024
        $small = new Round('gpt', $bag, ['max_tokens' => 1024]);
        $this->makeProcessor($budget, keepRecent: 0, maxOutputTokens: 8_192)->process($small);
        self::assertFalse($bag->getMessages()[1]->getMetadata()->has('ada_context_elided'));

        $large = new Round('gpt', $bag);
        $this->makeProcessor($budget, keepRecent: 0, maxOutputTokens: 8_192)->process($large);
        self::assertTrue($bag->getMessages()[1]->getMetadata()->has('ada_context_elided'));
    }

    /**
     * @return array{platform: string, model: string, options: array<string, mixed>, reasoning: null, privacy: string, label: string, description: string, quota_multiplier: float, is_default: bool, inline_memory: bool, vision: bool, context_budget_tokens: int|null}
     */
    private function tierRow(?int $contextBudget): array
    {
        return [
            'platform' => 'p', 'model' => 'm', 'options' => [], 'reasoning' => null, 'privacy' => 'public',
            'label' => 'T', 'description' => '', 'quota_multiplier' => 1.0, 'is_default' => true,
            'inline_memory' => true, 'vision' => false, 'context_budget_tokens' => $contextBudget,
        ];
    }

    private function processorForTier(int $globalBudget, ?int $tierBudget): ContextBudgetRoundProcessor
    {
        $context = new ConversationContext();
        $context->set((new Conversation())->setModel('t'));

        return new ContextBudgetRoundProcessor(
            new TokenEstimator(),
            $context,
            new NullLogger(),
            $globalBudget,
            0,
            0,
            new ActiveTierResolver($context, new SubagentScope(), new ConfiguredTiers(['t' => $this->tierRow($tierBudget)])),
        );
    }

    public function testTheModelsOwnBudgetOverridesTheGlobalOne(): void
    {
        $bag = new MessageBag(Message::forSystem('Base.'), $this->toolCallMessage('1', 'web_fetch', str_repeat('x', 20_000)));

        $this->processorForTier(100, 1_000_000)->process(new Round('gpt', $bag));
        self::assertFalse($bag->getMessages()[1]->getMetadata()->has('ada_context_elided'), 'a roomy model is not squeezed by the global budget');

        $this->processorForTier(1_000_000, 100)->process(new Round('gpt', $bag));
        self::assertTrue($bag->getMessages()[1]->getMetadata()->has('ada_context_elided'), 'a small model is guarded even under a roomy global budget');
    }

    public function testAModelBudgetOfZeroTurnsTheGuardOffForThatModel(): void
    {
        $bag = new MessageBag(Message::forSystem('Base.'), $this->toolCallMessage('1', 'web_fetch', str_repeat('x', 20_000)));

        $this->processorForTier(100, 0)->process(new Round('gpt', $bag));

        self::assertFalse($bag->getMessages()[1]->getMetadata()->has('ada_context_elided'));
    }
}

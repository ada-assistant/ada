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

namespace App\Tests\Ai\Subagent;

use App\Ai\ConversationContext;
use App\Ai\PromptCacheKey;
use App\Ai\Subagent\SubagentRunner;
use App\Ai\Subagent\SubagentScope;
use App\Ai\Subagent\SubagentUsageCollector;
use App\Ai\Tier\ActiveTierResolver;
use App\Ai\Tier\ConfiguredTiers;
use App\Ai\Tier\ReasoningModes;
use App\Ai\Tier\Tier;
use App\Entity\Conversation;
use App\Entity\MemoryFact;
use App\Entity\MemoryTheme;
use App\Entity\User;
use App\Enum\PrivacyLevel;
use App\Enum\UsageSource;
use App\Memory\MemoryPin;
use App\Memory\UserMemoryProvider;
use App\Privacy\PrivacyPolicy;
use App\Quota\TokenQuotaManager;
use App\Repository\MemoryFactRepository;
use App\Repository\MemoryRepository;
use App\Repository\MemoryThemeRepository;
use App\Tests\Double\RecordingAgent;
use App\Tests\Double\StubAgentFactory;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\AI\Agent\Input;
use Symfony\AI\Platform\Message\MessageBag;
use Symfony\AI\Platform\Message\UserMessage;
use Symfony\AI\Platform\Result\TextResult;
use Symfony\AI\Platform\TokenUsage\TokenUsage;
use Symfony\Bundle\SecurityBundle\Security;

final class SubagentRunnerTest extends TestCase
{
    public function testTheCallIsNonStreamingAndCappedAtTheSubagentOutputBudget(): void
    {
        $agent = new RecordingAgent(new TextResult('Report.'));
        $runner = $this->makeRunner($agent);

        $runner->run('Compare A and B.', $this->tier(options: ['temperature' => 0.3]));

        self::assertArrayNotHasKey('stream', $agent->options);
        self::assertArrayNotHasKey('stream_options', $agent->options);
        self::assertSame(1024, $agent->options['max_tokens']);
        // per-model options ride along, exactly like AssistantStreamer::callOptions()
        self::assertSame(0.3, $agent->options['temperature']);
    }

    public function testTheSubTaskHasItsOwnCacheKeyApartFromTheConversations(): void
    {
        $agent = new RecordingAgent(new TextResult('Report.'));
        $this->makeRunner($agent)->run('Compare A and B.', $this->tier());

        self::assertMatchesRegularExpression('/^ada-[A-Za-z0-9_-]{32}$/', $agent->options['prompt_cache_key']);
        self::assertSame(PromptCacheKey::for('', 7, 'subtask'), $agent->options['prompt_cache_key']);
        self::assertNotSame(PromptCacheKey::for('', 7), $agent->options['prompt_cache_key']);
    }

    public function testAModelOptionOverridesTheGlobalOutputBudget(): void
    {
        $agent = new RecordingAgent(new TextResult('Report.'));
        $runner = $this->makeRunner($agent);

        $runner->run('Compare A and B.', $this->tier(options: ['max_tokens' => 512]));

        self::assertSame(512, $agent->options['max_tokens']);
    }

    /**
     * A sub-task never thinks: whatever the conversation's own pick, it runs on the mode flagged
     * "internal" — a thinking trace would eat the whole subagent output budget and come back as
     * an empty report.
     */
    public function testTheSubTaskAlwaysRunsOnTheInternalReasoningMode(): void
    {
        $agent = new RecordingAgent(new TextResult('Report.'));
        $runner = $this->makeRunner($agent);

        // "deep" is declared first (so it is the model's default), "off" carries the flag
        $reasoning = new ReasoningModes([
            'deep' => ['label' => 'Deep', 'description' => '', 'options' => ['reasoning_effort' => 'high'], 'is_internal' => false, 'is_default' => true],
            'off' => ['label' => 'Off', 'description' => '', 'options' => ['reasoning_effort' => 'none'], 'is_internal' => true, 'is_default' => false],
        ]);

        // the knob is also left in the model's base options: the mode has to outrank it
        $runner->run('Compare A and B.', $this->tier(options: ['reasoning_effort' => 'high'], reasoning: $reasoning));

        self::assertSame('none', $agent->options['reasoning_effort']);
    }

    public function testAModelWithoutReasoningModesIsLeftAlone(): void
    {
        $agent = new RecordingAgent(new TextResult('Report.'));

        $this->makeRunner($agent)->run('Compare A and B.', $this->tier(options: ['temperature' => 0.7]));

        self::assertSame(0.7, $agent->options['temperature']);
        self::assertArrayNotHasKey('reasoning_effort', $agent->options);
    }

    public function testTheSubTaskStartsFromAFreshMessageBag(): void
    {
        $agent = new RecordingAgent(new TextResult('Report.'));
        $runner = $this->makeRunner($agent);

        $runner->run('Compare A and B.', $this->tier());

        self::assertInstanceOf(MessageBag::class, $agent->input);

        $messages = $agent->input->getMessages();
        self::assertCount(1, $messages);
        self::assertInstanceOf(UserMessage::class, $messages[0]);
        self::assertSame('Compare A and B.', $messages[0]->asText());
    }

    public function testTheScopeIsOpenDuringTheCallAndClosedAfterwards(): void
    {
        $scope = new SubagentScope();
        $agent = new RecordingAgent(new TextResult('Report.'));
        $agent->observe($scope);

        $this->makeRunner($agent, $scope)->run('Compare A and B.', $this->tier());

        self::assertTrue($agent->scopeWasActive);
        self::assertFalse($scope->isActive());
    }

    public function testTheScopeIsClosedWhenTheSubTaskThrows(): void
    {
        $scope = new SubagentScope();
        $agent = new RecordingAgent(new \RuntimeException('boom'));

        try {
            $this->makeRunner($agent, $scope)->run('Compare A and B.', $this->tier());
            self::fail('The exception should bubble up to the tool.');
        } catch (\RuntimeException $e) {
            self::assertSame('boom', $e->getMessage());
        }

        self::assertFalse($scope->isActive());
    }

    public function testUsageIsMeteredWithTheSubAgentTier(): void
    {
        $result = new TextResult('Report.');
        $result->getMetadata()->add('token_usage', new TokenUsage(promptTokens: 120, completionTokens: 30));

        $tier = $this->tier(name: 'expert', quotaMultiplier: 3.0);
        $owner = new User();

        $quota = $this->createMock(TokenQuotaManager::class);
        $quota->expects(self::once())
            ->method('recordUsage')
            ->with($owner, 120, 30, $tier, UsageSource::SUBTASK, 0);

        $runner = $this->makeRunner(new RecordingAgent($result), quota: $quota, owner: $owner);

        $subagentResult = $runner->run('Compare A and B.', $tier);

        self::assertSame(120, $subagentResult->promptTokens);
        self::assertSame(30, $subagentResult->completionTokens);
    }

    /**
     * The vendor AgentProcessor returns only the last result of its tool loop, so the final
     * metadata alone would bill one completion out of N — and the prompt is re-sent every round.
     */
    public function testEveryCompletionOfAToolLoopIsBilled(): void
    {
        $result = new TextResult('Report.');
        $result->getMetadata()->add('token_usage', new TokenUsage(promptTokens: 900, completionTokens: 40));

        $collector = new SubagentUsageCollector();
        $agent = new RecordingAgent($result);
        // what SubagentUsageListener does on each invocation of a three-round sub-task
        $agent->onCall = static function () use ($collector): void {
            $collector->add(500, 20);
            $collector->add(700, 30);
            $collector->add(900, 40);
        };

        $tier = $this->tier();
        $owner = new User();

        $quota = $this->createMock(TokenQuotaManager::class);
        $quota->expects(self::once())
            ->method('recordUsage')
            ->with($owner, 2100, 90, $tier, UsageSource::SUBTASK, 0);

        $result = $this->makeRunner($agent, quota: $quota, owner: $owner, collector: $collector)->run('Compare A and B.', $tier);

        self::assertSame(2100, $result->promptTokens);
        self::assertSame(90, $result->completionTokens);
    }

    public function testTokensSpentBeforeAFailureAreStillBilled(): void
    {
        $collector = new SubagentUsageCollector();
        $agent = new RecordingAgent(new \RuntimeException('boom'));
        $agent->onCall = static fn () => $collector->add(400, 15);

        $tier = $this->tier();
        $owner = new User();

        $quota = $this->createMock(TokenQuotaManager::class);
        $quota->expects(self::once())
            ->method('recordUsage')
            ->with($owner, 400, 15, $tier, UsageSource::SUBTASK, 0);

        $this->expectException(\RuntimeException::class);

        $this->makeRunner($agent, quota: $quota, owner: $owner, collector: $collector)->run('Compare A and B.', $tier);
    }

    public function testAMeteringFailureDoesNotSinkAUsableReport(): void
    {
        $quota = $this->createMock(TokenQuotaManager::class);
        $quota->expects(self::once())->method('recordUsage')->willThrowException(new \RuntimeException('database gone'));

        $runner = $this->makeRunner(new RecordingAgent(new TextResult('Report.')), quota: $quota);

        self::assertSame('Report.', $runner->run('Compare A and B.', $this->tier())->report);
    }

    public function testAnInlineThinkBlockNeverBecomesTheReport(): void
    {
        $agent = new RecordingAgent(new TextResult("<think>let me look this up</think>\nA and B differ on price."));

        $result = $this->makeRunner($agent)->run('Compare A and B.', $this->tier());

        self::assertSame('A and B differ on price.', $result->report);
    }

    /**
     * The scenario App\Privacy\PrivacyPolicy exists to prevent: a delegation into a PUBLIC tier
     * must not read a PRIVATE fact, even though the parent conversation itself may be PRIVATE.
     * PrivacyPolicy::effectiveLevel() has to consult SubagentScope::activeTier() — set by
     * SubagentRunner for exactly the duration of the blocking call — ahead of the conversation's
     * own tier, or the sub-agent's own turn would see the whole private store.
     */
    public function testADelegationIntoAPublicTierNeverSeesAPrivateFact(): void
    {
        $owner = new User();
        (new \ReflectionProperty(User::class, 'id'))->setValue($owner, 1);

        $theme = (new MemoryTheme())->setOwner($owner)->setName('Notes');
        (new \ReflectionProperty(MemoryTheme::class, 'id'))->setValue($theme, 1);
        $privateFact = (new MemoryFact())->setContent('Undergoing medical treatment')->setPrivacy(PrivacyLevel::PRIVATE);
        $theme->addFact($privateFact);

        // these stand in for real SQL filtering (MemoryFactRepository::findByOwner()'s
        // "WHERE f.privacy IN (:levels)"), so the fact must only come back when PRIVATE is
        // actually among the requested levels — an unconditional stub would defeat the point of
        // this test by handing back the private fact whatever readableLevels() resolved to
        $themeRepo = $this->createStub(MemoryThemeRepository::class);
        $themeRepo->method('findByOwner')->willReturn([$theme]);
        $factRepo = $this->createStub(MemoryFactRepository::class);
        $factRepo->method('findByOwner')->willReturnCallback(
            static fn (User $u, array $levels): array => \in_array(PrivacyLevel::PRIVATE, $levels, true) ? [$privateFact] : [],
        );
        $memRepo = $this->createStub(MemoryRepository::class);
        $memRepo->method('findByOwner')->willReturn([]);
        $memRepo->method('countByOwner')->willReturn(0);

        $scope = new SubagentScope();
        $context = new ConversationContext();
        $context->set((new Conversation())->setOwner($owner));

        // no tier is configured PRIVATE here on purpose: effectiveLevel() must resolve from the
        // active sub-agent tier passed to run() below, never fall through to a conversation default
        $configuredTiers = new ConfiguredTiers(['default' => [
            'label' => 'Default', 'description' => '', 'platform' => 'p', 'model' => 'm',
            'options' => [], 'quota_multiplier' => 1.0, 'is_default' => true, 'reasoning' => null,
            'privacy' => 'private', 'inline_memory' => true, 'vision' => false,
        ]]);
        $provider = new UserMemoryProvider(
            $this->createStub(Security::class),
            $context,
            new PrivacyPolicy($context, $scope, $configuredTiers),
            new MemoryPin(),
            new ActiveTierResolver($context, $scope, $configuredTiers),
            $memRepo,
            $themeRepo,
            $factRepo,
        );

        $renderedDuringDelegation = null;
        $agent = new RecordingAgent(new TextResult('Report.'));
        // stands in for the sub-agent's own turn reading memory while SubagentScope is active —
        // exactly the window SubagentRunner opens around agent->call()
        $agent->onCall = static function () use ($provider, &$renderedDuringDelegation): void {
            $result = $provider->load(new Input('gpt', new MessageBag()));
            $renderedDuringDelegation = [] === $result ? '' : $result[0]->getContent();
        };

        $publicTier = $this->tier(name: 'public-sub', privacy: PrivacyLevel::PUBLIC);
        $this->makeRunner($agent, $scope, owner: $owner)->run('Summarize recent activity.', $publicTier);

        self::assertNotNull($renderedDuringDelegation);
        self::assertStringNotContainsString('Undergoing medical treatment', $renderedDuringDelegation);
        self::assertStringNotContainsString('Notes', $renderedDuringDelegation, 'a theme with no readable fact must not even be named');
    }

    private function makeRunner(
        RecordingAgent $agent,
        ?SubagentScope $scope = null,
        ?TokenQuotaManager $quota = null,
        ?User $owner = null,
        ?SubagentUsageCollector $collector = null,
    ): SubagentRunner {
        $conversation = (new Conversation())->setOwner($owner ?? new User());
        (new \ReflectionProperty(Conversation::class, 'id'))->setValue($conversation, 7);

        $context = new ConversationContext();
        $context->set($conversation);

        return new SubagentRunner(
            new StubAgentFactory($agent),
            $scope ?? new SubagentScope(),
            $collector ?? new SubagentUsageCollector(),
            $context,
            $quota ?? $this->createStub(TokenQuotaManager::class),
            new NullLogger(),
            1024,
        );
    }

    /**
     * @param array<string, mixed> $options
     */
    private function tier(string $name = 'fast', array $options = [], float $quotaMultiplier = 1.0, ?ReasoningModes $reasoning = null, PrivacyLevel $privacy = PrivacyLevel::PUBLIC): Tier
    {
        return new Tier(
            name: $name,
            label: ucfirst($name),
            description: '',
            platform: 'test',
            model: 'test-model',
            options: $options,
            quotaMultiplier: $quotaMultiplier,
            isDefault: true,
            reasoning: $reasoning,
            privacy: $privacy,
        );
    }
}

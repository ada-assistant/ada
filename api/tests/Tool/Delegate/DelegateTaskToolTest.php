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

namespace App\Tests\Tool\Delegate;

use App\Ai\ConversationContext;
use App\Ai\Subagent\DelegationPolicy;
use App\Ai\Subagent\SubagentCancelledException;
use App\Ai\Subagent\SubagentRunner;
use App\Ai\Subagent\SubagentScope;
use App\Ai\Subagent\SubagentUsageCollector;
use App\Ai\Tier\ActiveTierResolver;
use App\Ai\Tier\ConfiguredTiers;
use App\Entity\Conversation;
use App\Entity\User;
use App\Quota\TokenQuotaManager;
use App\Tests\Double\RecordingAgent;
use App\Tests\Double\StubAgentFactory;
use App\Tool\Delegate\DelegateTaskTool;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\AI\Platform\Result\ResultInterface;
use Symfony\AI\Platform\Result\TextResult;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpClient\Exception\TransportException;

final class DelegateTaskToolTest extends TestCase
{
    public function testTheReportComesBackOnTheDefaultTier(): void
    {
        $tool = $this->makeTool(new TextResult('A costs less than B.'));

        $payload = $this->decode($tool('Compare A and B.'));

        self::assertSame('ok', $payload['status']);
        self::assertSame('fast', $payload['tier']);
        self::assertSame('A costs less than B.', $payload['report']);
        self::assertArrayNotHasKey('note', $payload);
    }

    public function testTheReportIsKeptOnTheScopeForTheTurn(): void
    {
        $scope = new SubagentScope();
        $tool = $this->makeTool(new TextResult('A costs less than B.'), $scope);

        $tool('Compare A and B.');

        self::assertSame(['A costs less than B.'], $scope->reports());
    }

    public function testTheConfiguredTierRunsTheSubTask(): void
    {
        $tool = $this->makeTool(new TextResult('Report.'), subagentTier: 'expert');

        $payload = $this->decode($tool('Compare A and B.'));

        self::assertSame('expert', $payload['tier']);
        self::assertArrayNotHasKey('note', $payload);
    }

    public function testAPrivateConversationNeverDelegatesToAPublicTier(): void
    {
        $agent = new RecordingAgent(new TextResult('Report.'));
        $tool = $this->makeTool($agent, subagentTier: 'fast', conversationTier: 'home');

        $payload = $this->decode($tool('Compare A and B.'));

        self::assertSame('ok', $payload['status']);
        self::assertSame('home', $payload['tier']);
        self::assertStringContainsString('own tier', $payload['note']);
    }

    public function testAPrivateConversationMayDelegateToAnotherPrivateTier(): void
    {
        $tool = $this->makeTool(new TextResult('Report.'), subagentTier: 'home-small', conversationTier: 'home');

        $payload = $this->decode($tool('Compare A and B.'));

        self::assertSame('home-small', $payload['tier']);
        self::assertArrayNotHasKey('note', $payload);
    }

    public function testAPublicConversationMayDelegateToAPrivateTier(): void
    {
        $tool = $this->makeTool(new TextResult('Report.'), subagentTier: 'home', conversationTier: 'fast');

        self::assertSame('home', $this->decode($tool('Compare A and B.'))['tier']);
    }

    public function testAnEmptyTaskIsRejected(): void
    {
        $tool = $this->makeTool(new TextResult('Report.'));

        $this->expectException(\InvalidArgumentException::class);

        $tool('');
    }

    public function testASubAgentCannotDelegateFurther(): void
    {
        $scope = new SubagentScope();
        $scope->enter();

        $agent = new RecordingAgent(new TextResult('Report.'));
        $tool = $this->makeTool($agent, $scope);

        $payload = $this->decode($tool('Compare A and B.'));

        self::assertSame('refused', $payload['status']);
        self::assertSame(0, $agent->calls);
    }

    public function testDelegationsAreCappedPerTurn(): void
    {
        $agent = new RecordingAgent(new TextResult('Report.'));
        $tool = $this->makeTool($agent, maxDelegations: 2);

        for ($i = 1; $i <= 2; ++$i) {
            self::assertSame('ok', $this->decode($tool('Sub-task '.$i))['status']);
        }

        $payload = $this->decode($tool('Sub-task 3'));

        self::assertSame('refused', $payload['status']);
        self::assertSame(2, $agent->calls, 'The third delegation must not reach the agent.');
        self::assertStringNotContainsString('your own tools', $payload['reason'], 'A refusal must not send the turn back to reading itself.');
    }

    /**
     * The delegation count is the belt; the clock is the braces — what has to fit inside the
     * transport's redelivery timeout is the turn, however few delegations it took.
     */
    public function testANewDelegationIsRefusedOnceTheTurnDeadlineIsSpent(): void
    {
        $clock = new MockClock();
        $scope = new SubagentScope($clock, maxDuration: 60.0);

        $agent = new RecordingAgent(new TextResult('Report.'));
        $tool = $this->makeTool($agent, $scope);

        self::assertSame('ok', $this->decode($tool('First sub-task'))['status']);

        $clock->sleep(61);

        $payload = $this->decode($tool('Second sub-task'));

        self::assertSame('refused', $payload['status']);
        self::assertStringContainsString('61s', $payload['reason']);
        self::assertStringNotContainsString('your own tools', $payload['reason']);
        self::assertSame(1, $agent->calls, 'The second delegation must not reach the agent.');
    }

    public function testAStoppedTurnIsReportedAsCancelled(): void
    {
        $tool = $this->makeTool(new SubagentCancelledException('stopped'));

        $payload = $this->decode($tool('Compare A and B.'));

        self::assertSame('cancelled', $payload['status']);
        self::assertStringContainsString('do not retry', $payload['reason']);
    }

    public function testAFailedSubTaskTellsTheModelNotToRedelegate(): void
    {
        $tool = $this->makeTool(new \RuntimeException('the provider is down'));

        $payload = $this->decode($tool('Compare A and B.'));

        self::assertSame('error', $payload['status']);
        self::assertStringContainsString('the provider is down', $payload['reason']);
        self::assertStringContainsString('Do not re-delegate', $payload['reason']);
    }

    public function testATimedOutSubTaskAsksTheModelToNarrowIt(): void
    {
        $tool = $this->makeTool(new TransportException('Idle timeout reached for "http://llm/v1/chat/completions".'));

        $payload = $this->decode($tool('Compare A and B.'));

        self::assertSame('error', $payload['status']);
        self::assertStringContainsString('timed out', $payload['reason']);
        self::assertStringContainsString('narrow it', $payload['reason']);
        self::assertStringNotContainsString('llm/v1', $payload['reason']);
    }

    public function testAnEmptyReportIsNotPassedOffAsAnAnswer(): void
    {
        $tool = $this->makeTool(new TextResult('   '));

        $payload = $this->decode($tool('Compare A and B.'));

        self::assertSame('empty', $payload['status']);
    }

    private function makeTool(RecordingAgent|ResultInterface|\Throwable $outcome, ?SubagentScope $scope = null, string $subagentTier = '', string $conversationTier = 'fast', int $maxDelegations = 3): DelegateTaskTool
    {
        $scope ??= new SubagentScope();
        $agent = $outcome instanceof RecordingAgent ? $outcome : new RecordingAgent($outcome);

        $context = new ConversationContext();
        $context->set((new Conversation())->setOwner(new User())->setModel($conversationTier));

        $runner = new SubagentRunner(
            new StubAgentFactory($agent),
            $scope,
            new SubagentUsageCollector(),
            $context,
            $this->createStub(TokenQuotaManager::class),
            new NullLogger(),
            1024,
        );

        $tiers = $this->tiers();

        return new DelegateTaskTool($runner, $scope, new DelegationPolicy($context, $scope, $tiers, new ActiveTierResolver($context, $scope, $tiers), new NullLogger(), $subagentTier), new NullLogger(), $maxDelegations);
    }

    private function tiers(): ConfiguredTiers
    {
        return new ConfiguredTiers([
            'fast' => $this->row(['label' => 'Fast', 'is_default' => true]),
            'expert' => $this->row(['label' => 'Expert']),
            'home' => $this->row(['label' => 'Home', 'privacy' => 'private']),
            'home-small' => $this->row(['label' => 'Home small', 'privacy' => 'private']),
        ]);
    }

    /**
     * @param array<string, mixed> $overrides
     *
     * @return array{platform: string, model: string, options: array<string, mixed>, reasoning: array<string, array{label: string, description: string, options: array<string, mixed>, is_internal: bool, is_default: bool}>|null, privacy: string, label: string, description: string, quota_multiplier: float, is_default: bool, inline_memory: bool, vision: bool}
     */
    private function row(array $overrides = []): array
    {
        return array_merge([
            'platform' => 'test',
            'model' => 'test-model',
            'options' => [],
            'reasoning' => null,
            'privacy' => 'public',
            'label' => 'Fast',
            'description' => '',
            'quota_multiplier' => 1.0,
            'is_default' => false,
            'inline_memory' => true,
            'vision' => false,
        ], $overrides);
    }

    /**
     * @return array<string, mixed>
     */
    private function decode(string $json): array
    {
        $decoded = json_decode($json, true, 512, \JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);

        return $decoded;
    }
}

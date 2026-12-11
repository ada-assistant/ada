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
use App\Ai\Subagent\DelegationPolicy;
use App\Ai\Subagent\SubagentScope;
use App\Ai\Tier\ActiveTierResolver;
use App\Ai\Tier\ConfiguredTiers;
use App\Entity\Conversation;
use App\Enum\ConversationSurface;
use App\Enum\ConversationType;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

final class DelegationPolicyTest extends TestCase
{
    public function testAChatNeverDelegates(): void
    {
        self::assertFalse($this->policy(ConversationType::CHAT, 'fast', 'expert')->isAvailable());
    }

    public function testACliConversationAlwaysDelegatesEvenOnItsOwnTier(): void
    {
        self::assertTrue($this->policy(ConversationType::CHAT, 'fast', 'fast', surface: ConversationSurface::CLI)->isAvailable());
        self::assertTrue($this->policy(ConversationType::CHAT, 'fast', 'expert', surface: ConversationSurface::CLI)->isAvailable());
    }

    public function testACliSubTaskNeverDelegates(): void
    {
        $scope = new SubagentScope();
        $scope->enter();

        self::assertFalse($this->policy(ConversationType::CHAT, 'fast', 'expert', $scope, ConversationSurface::CLI)->isAvailable());
    }

    public function testOnlyAScheduledTurnLimitsItsDirectReads(): void
    {
        self::assertTrue($this->policy(ConversationType::SCHEDULED, 'expert', 'fast')->limitsDirectReads());
        self::assertFalse($this->policy(ConversationType::CHAT, 'fast', 'expert', surface: ConversationSurface::CLI)->limitsDirectReads());
    }

    public function testAPrivateCliConversationStaysOnItsOwnTierWhenTheConfiguredOneIsPublic(): void
    {
        $policy = $this->policy(ConversationType::CHAT, 'home', 'fast', surface: ConversationSurface::CLI);

        self::assertSame('home', $policy->subtaskTier()[0]->name);
        self::assertStringContainsString('own tier', (string) $policy->subtaskTier()[1]);
    }

    public function testAScheduledTurnDelegatesToAnotherTier(): void
    {
        self::assertTrue($this->policy(ConversationType::SCHEDULED, 'expert', 'fast')->isAvailable());
    }

    public function testDelegatingToTheConversationsOwnTierSavesNothing(): void
    {
        self::assertFalse($this->policy(ConversationType::SCHEDULED, 'fast', 'fast')->isAvailable());
    }

    public function testAPrivateConversationFallingBackOnItsOwnTierSavesNothing(): void
    {
        $policy = $this->policy(ConversationType::SCHEDULED, 'home', 'fast');

        self::assertFalse($policy->isAvailable());
        self::assertSame('home', $policy->subtaskTier()[0]->name);
        self::assertStringContainsString('own tier', (string) $policy->subtaskTier()[1]);
    }

    public function testASubTaskNeverDelegates(): void
    {
        $scope = new SubagentScope();
        $scope->enter();

        self::assertFalse($this->policy(ConversationType::SCHEDULED, 'expert', 'fast', $scope)->isAvailable());
    }

    public function testAPrivateConversationMayDelegateToAnotherPrivateTier(): void
    {
        $policy = $this->policy(ConversationType::SCHEDULED, 'home', 'home-small');

        self::assertTrue($policy->isAvailable());
        self::assertSame(['home-small', null], [$policy->subtaskTier()[0]->name, $policy->subtaskTier()[1]]);
    }

    private function policy(ConversationType $type, string $conversationTier, string $subagentTier, ?SubagentScope $scope = null, ConversationSurface $surface = ConversationSurface::WEB): DelegationPolicy
    {
        $scope ??= new SubagentScope();
        $context = new ConversationContext();
        $context->set((new Conversation())->setType($type)->setSurface($surface)->setModel($conversationTier));
        $tiers = new ConfiguredTiers([
            'fast' => $this->row(['is_default' => true]),
            'expert' => $this->row([]),
            'home' => $this->row(['privacy' => 'private']),
            'home-small' => $this->row(['privacy' => 'private']),
        ]);

        return new DelegationPolicy($context, $scope, $tiers, new ActiveTierResolver($context, $scope, $tiers), new NullLogger(), $subagentTier);
    }

    /**
     * @param array<string, mixed> $overrides
     *
     * @return array{platform: string, model: string, options: array<string, mixed>, reasoning: null, privacy: string, label: string, description: string, quota_multiplier: float, is_default: bool, inline_memory: bool, vision: bool}
     */
    private function row(array $overrides): array
    {
        return array_merge([
            'platform' => 'test',
            'model' => 'test-model',
            'options' => [],
            'reasoning' => null,
            'privacy' => 'public',
            'label' => 'Tier',
            'description' => '',
            'quota_multiplier' => 1.0,
            'is_default' => false,
            'inline_memory' => true,
            'vision' => false,
        ], $overrides);
    }
}

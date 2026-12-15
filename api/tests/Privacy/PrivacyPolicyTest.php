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

namespace App\Tests\Privacy;

use App\Ai\ConversationContext;
use App\Ai\Subagent\SubagentScope;
use App\Ai\Tier\ConfiguredTiers;
use App\Ai\Tier\Tier;
use App\Channel\ChannelSettings;
use App\Channel\ChannelSettingsProvider;
use App\Entity\Conversation;
use App\Entity\User;
use App\Enum\PrivacyLevel;
use App\Privacy\PrivacyPolicy;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

final class PrivacyPolicyTest extends TestCase
{
    private static function tiers(string $defaultPrivacy): ConfiguredTiers
    {
        return new ConfiguredTiers(['default' => [
            'label' => 'Default', 'description' => '', 'platform' => 'p', 'model' => 'm',
            'options' => [], 'quota_multiplier' => 1.0, 'is_default' => true, 'reasoning' => null,
            'privacy' => $defaultPrivacy, 'inline_memory' => true, 'vision' => false,
        ]]);
    }

    public function testEffectiveLevelFailsClosedToPublicWithNoContextAtAll(): void
    {
        $policy = new PrivacyPolicy(new ConversationContext(), new SubagentScope(), self::tiers('private'));

        // no conversation, no subagent — no context means no trust, whatever the default tier is
        self::assertSame(PrivacyLevel::PUBLIC, $policy->effectiveLevel());
    }

    public function testEffectiveLevelResolvesFromTheConversationsTier(): void
    {
        $context = new ConversationContext();
        $context->set((new Conversation())->setOwner(new User()));

        $policy = new PrivacyPolicy($context, new SubagentScope(), self::tiers('private'));

        self::assertSame(PrivacyLevel::PRIVATE, $policy->effectiveLevel());
    }

    #[TestWith(['private', PrivacyLevel::PRIVATE])]
    #[TestWith(['public', PrivacyLevel::PUBLIC])]
    public function testAConversationHeldInAMessagingAppReadsAtMostWhatThePlatformMay(string $platformPrivacy, PrivacyLevel $expected): void
    {
        $context = new ConversationContext();
        $context->set((new Conversation())->setOwner(new User())->setChannel('mattermost'));
        $channels = $this->createStub(ChannelSettingsProvider::class);
        $channels->method('for')->willReturn(new ChannelSettings('mattermost', PrivacyLevel::fromConfig($platformPrivacy)));

        $policy = new PrivacyPolicy($context, new SubagentScope(), self::tiers('private'), channels: $channels);

        self::assertSame($expected, $policy->effectiveLevel());
    }

    public function testAPrivatePlatformNeverLiftsAPublicTier(): void
    {
        $context = new ConversationContext();
        $context->set((new Conversation())->setOwner(new User())->setChannel('mattermost'));
        $channels = $this->createStub(ChannelSettingsProvider::class);
        $channels->method('for')->willReturn(new ChannelSettings('mattermost', PrivacyLevel::PRIVATE));

        self::assertSame(PrivacyLevel::PUBLIC, new PrivacyPolicy($context, new SubagentScope(), self::tiers('public'), channels: $channels)->effectiveLevel());
    }

    public function testAPlatformThatIsNoLongerSetUpIsTrustedWithNothing(): void
    {
        $context = new ConversationContext();
        $context->set((new Conversation())->setOwner(new User())->setChannel('mattermost'));
        $channels = $this->createStub(ChannelSettingsProvider::class);
        $channels->method('for')->willReturn(null);

        self::assertSame(PrivacyLevel::PUBLIC, new PrivacyPolicy($context, new SubagentScope(), self::tiers('private'), channels: $channels)->effectiveLevel());
        self::assertSame(PrivacyLevel::PUBLIC, new PrivacyPolicy($context, new SubagentScope(), self::tiers('private'))->effectiveLevel());
    }

    public function testEffectiveLevelFallsBackToPublicWhenTheStoredTierIsUnknown(): void
    {
        $context = new ConversationContext();
        $context->set((new Conversation())->setOwner(new User())->setModel('gone'));

        // an unknown tier name clamps to the default tier — here PRIVATE
        $policy = new PrivacyPolicy($context, new SubagentScope(), self::tiers('private'));

        self::assertSame(PrivacyLevel::PRIVATE, $policy->effectiveLevel());
    }

    /**
     * The load-bearing case: a delegation into a public tier from a private conversation must not
     * leak private memory, so the sub-task reads at the lower of the two levels.
     */
    public function testEffectiveLevelFollowsAPublicSubagentTierUnderAPrivateConversation(): void
    {
        $context = new ConversationContext();
        $context->set((new Conversation())->setOwner(new User())); // resolves to PRIVATE below

        $scope = new SubagentScope();
        $subTier = new Tier('sub', 'Sub', '', 'p', 'm', [], 1.0, false, privacy: PrivacyLevel::PUBLIC);
        $scope->enter($subTier);

        $policy = new PrivacyPolicy($context, $scope, self::tiers('private'));

        self::assertSame(PrivacyLevel::PUBLIC, $policy->effectiveLevel());
    }

    /**
     * A sub-task's report flows back into the conversation: a private sub-tier under a public
     * conversation must not read private facts, or they would reach a public model.
     */
    public function testASubagentTierNeverReadsMoreThanTheConversation(): void
    {
        $context = new ConversationContext();
        $context->set((new Conversation())->setOwner(new User())); // resolves to PUBLIC below

        $scope = new SubagentScope();
        $scope->enter(new Tier('sub', 'Sub', '', 'p', 'm', [], 1.0, false, privacy: PrivacyLevel::PRIVATE));

        $policy = new PrivacyPolicy($context, $scope, self::tiers('public'));

        self::assertSame(PrivacyLevel::PUBLIC, $policy->effectiveLevel());
    }

    public function testEffectiveLevelFallsBackToTheConversationWhenTheScopeIsActiveButNoTierWasGiven(): void
    {
        // SubagentScope::enter() is nullable-tier for the many pre-existing tests that only care
        // whether a sub-task is running at all; PrivacyPolicy must degrade to the conversation
        // rather than silently trusting an unknown tier
        $context = new ConversationContext();
        $context->set((new Conversation())->setOwner(new User()));

        $scope = new SubagentScope();
        $scope->enter();

        $policy = new PrivacyPolicy($context, $scope, self::tiers('private'));

        self::assertSame(PrivacyLevel::PRIVATE, $policy->effectiveLevel());
    }

    public function testReadableLevelsMirrorsEffectiveLevel(): void
    {
        $context = new ConversationContext();
        $context->set((new Conversation())->setOwner(new User()));

        $public = new PrivacyPolicy($context, new SubagentScope(), self::tiers('public'));
        self::assertSame([PrivacyLevel::PUBLIC], $public->readableLevels());

        $private = new PrivacyPolicy($context, new SubagentScope(), self::tiers('private'));
        self::assertSame([PrivacyLevel::PUBLIC, PrivacyLevel::PRIVATE], $private->readableLevels());
    }

    public function testUtilityLevelReadsTheDeclaredParameter(): void
    {
        $context = new ConversationContext();
        $policy = new PrivacyPolicy($context, new SubagentScope(), self::tiers('private'), 'private');

        self::assertSame(PrivacyLevel::PRIVATE, $policy->utilityLevel());
    }

    public function testUtilityLevelDefaultsToPublic(): void
    {
        $context = new ConversationContext();
        $policy = new PrivacyPolicy($context, new SubagentScope(), self::tiers('private'));

        self::assertSame(PrivacyLevel::PUBLIC, $policy->utilityLevel());
    }

    public function testTheMemoryLevelIsItsOwnWhenTheMemoryModelHasOne(): void
    {
        $policy = new PrivacyPolicy(new ConversationContext(), new SubagentScope(), self::tiers('private'), 'public', 'private');

        self::assertSame(PrivacyLevel::PRIVATE, $policy->memoryLevel());
        self::assertSame(PrivacyLevel::PUBLIC, $policy->utilityLevel());
    }

    public function testTheMemoryLevelFollowsTheUtilityModelByDefault(): void
    {
        $private = new PrivacyPolicy(new ConversationContext(), new SubagentScope(), self::tiers('private'), 'private');
        $public = new PrivacyPolicy(new ConversationContext(), new SubagentScope(), self::tiers('private'));

        self::assertSame(PrivacyLevel::PRIVATE, $private->memoryLevel());
        self::assertSame(PrivacyLevel::PUBLIC, $public->memoryLevel());
    }
}

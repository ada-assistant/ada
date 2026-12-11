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

namespace App\Tests\Ai\Tier;

use App\Ai\ConversationContext;
use App\Ai\Subagent\SubagentScope;
use App\Ai\Tier\ActiveTierResolver;
use App\Ai\Tier\ConfiguredTiers;
use App\Ai\Tier\Tier;
use App\Entity\Conversation;
use PHPUnit\Framework\TestCase;

final class ActiveTierResolverTest extends TestCase
{
    public function testNoConversationAndNoDelegationResolvesToNothing(): void
    {
        $resolver = new ActiveTierResolver(new ConversationContext(), new SubagentScope(), self::tiers());

        self::assertNull($resolver->resolve());
    }

    public function testTheConversationTierIsResolvedThroughTheConfiguredClamp(): void
    {
        $context = new ConversationContext();
        $context->set((new Conversation())->setModel('gone'));

        $resolver = new ActiveTierResolver($context, new SubagentScope(), self::tiers());

        // an unknown stored name falls back to the default tier, exactly like everywhere else
        self::assertSame('fast', $resolver->resolve()?->name);
    }

    public function testADelegatedSubtaskTierWinsOverTheConversationTier(): void
    {
        $context = new ConversationContext();
        $context->set((new Conversation())->setModel('fast'));

        $scope = new SubagentScope();
        $sub = new Tier('sub', 'Sub', '', 'p', 'm', [], 1.0, false);
        $scope->enter($sub);

        try {
            self::assertSame($sub, (new ActiveTierResolver($context, $scope, self::tiers()))->resolve());
        } finally {
            $scope->leave();
        }

        self::assertSame('fast', (new ActiveTierResolver($context, $scope, self::tiers()))->resolve()->name);
    }

    private static function tiers(): ConfiguredTiers
    {
        return new ConfiguredTiers(['fast' => [
            'label' => 'Fast', 'description' => '', 'platform' => 'p', 'model' => 'm',
            'options' => [], 'quota_multiplier' => 1.0, 'is_default' => true, 'reasoning' => null,
            'privacy' => 'public', 'inline_memory' => true, 'vision' => false,
        ]]);
    }
}

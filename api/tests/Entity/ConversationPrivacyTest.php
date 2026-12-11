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

namespace App\Tests\Entity;

use App\Entity\Conversation;
use App\Enum\PrivacyLevel;
use PHPUnit\Framework\TestCase;

/**
 * markExposure() is a monotone ratchet: "the most permissive tier that has ever answered in this
 * conversation". It only ever moves PRIVATE -> PUBLIC, never back — a tier switched to PRIVATE
 * mid-conversation must not un-expose facts a public tier already read.
 */
final class ConversationPrivacyTest extends TestCase
{
    public function testDefaultsToPrivate(): void
    {
        self::assertSame(PrivacyLevel::PRIVATE, (new Conversation())->getPrivacy());
    }

    public function testAPublicTierLatchesTheConversationPublic(): void
    {
        $conversation = new Conversation();

        $conversation->markExposure(PrivacyLevel::PUBLIC);

        self::assertSame(PrivacyLevel::PUBLIC, $conversation->getPrivacy());
    }

    public function testAPrivateTierNeverDowngradesAnAlreadyPublicConversation(): void
    {
        $conversation = new Conversation();

        $conversation->markExposure(PrivacyLevel::PUBLIC);
        $conversation->markExposure(PrivacyLevel::PRIVATE);

        self::assertSame(PrivacyLevel::PUBLIC, $conversation->getPrivacy());
    }

    public function testRepeatedPrivateExposureStaysPrivate(): void
    {
        $conversation = new Conversation();

        $conversation->markExposure(PrivacyLevel::PRIVATE);
        $conversation->markExposure(PrivacyLevel::PRIVATE);

        self::assertSame(PrivacyLevel::PRIVATE, $conversation->getPrivacy());
    }
}

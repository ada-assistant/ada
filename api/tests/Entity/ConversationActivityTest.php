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
use PHPUnit\Framework\TestCase;

/**
 * Pins down $lastActivityAt as the sole driver of isUnread(): only user-visible content
 * (markActivity()) may move it, and everything else that dirties the entity — a title, a skill
 * unlock, a summary fold, a consolidation watermark — must not.
 */
final class ConversationActivityTest extends TestCase
{
    public function testConstructorSetsAnInitialActivityTimestamp(): void
    {
        $conversation = new Conversation();

        self::assertNotNull($conversation->getLastActivityAt());
    }

    public function testMarkActivityMovesTheTimestampForward(): void
    {
        $conversation = new Conversation();
        $before = $conversation->getLastActivityAt();

        $conversation->markActivity(new \DateTimeImmutable('+1 hour'));

        self::assertNotSame($before, $conversation->getLastActivityAt());
        self::assertGreaterThan($before, $conversation->getLastActivityAt());
    }

    public function testMarkActivityDefaultsToNow(): void
    {
        $conversation = new Conversation();

        $conversation->markActivity();

        self::assertEqualsWithDelta(
            (new \DateTimeImmutable())->getTimestamp(),
            $conversation->getLastActivityAt()?->getTimestamp(),
            2,
        );
    }

    public function testSetTitleDoesNotMoveActivity(): void
    {
        $conversation = new Conversation();
        $before = $conversation->getLastActivityAt();

        $conversation->setTitle('Renamed');

        self::assertSame($before, $conversation->getLastActivityAt());
    }

    public function testUnlockSkillDoesNotMoveActivity(): void
    {
        $conversation = new Conversation();
        $before = $conversation->getLastActivityAt();

        $conversation->unlockSkill('weather');

        self::assertSame($before, $conversation->getLastActivityAt());
    }

    public function testSetSummaryDoesNotMoveActivity(): void
    {
        $conversation = new Conversation();
        $before = $conversation->getLastActivityAt();

        $conversation->setSummary('A recap of the conversation so far.');

        self::assertSame($before, $conversation->getLastActivityAt());
    }

    public function testSetConsolidatedUntilIdDoesNotMoveActivity(): void
    {
        $conversation = new Conversation();
        $before = $conversation->getLastActivityAt();

        $conversation->setConsolidatedUntilId(42);

        self::assertSame($before, $conversation->getLastActivityAt());
    }

    public function testIsUnreadIsFalseWhenNeverRead(): void
    {
        $conversation = new Conversation();
        $conversation->markActivity();

        self::assertFalse($conversation->isUnread());
    }

    public function testIsUnreadIsFalseAtExactEquality(): void
    {
        $conversation = new Conversation();
        $now = new \DateTimeImmutable();
        $conversation->markActivity($now);
        $conversation->markRead();
        (new \ReflectionProperty(Conversation::class, 'lastReadAt'))->setValue($conversation, $now);

        self::assertFalse($conversation->isUnread());
    }

    public function testIsUnreadIsTrueWhenActivityFollowsTheReadMark(): void
    {
        $conversation = new Conversation();
        $conversation->markActivity(new \DateTimeImmutable('-1 hour'));
        $conversation->markRead();
        (new \ReflectionProperty(Conversation::class, 'lastReadAt'))->setValue($conversation, new \DateTimeImmutable('-2 hours'));

        self::assertTrue($conversation->isUnread());
    }

    public function testIsUnreadIsFalseWhenActivityIsNull(): void
    {
        $conversation = new Conversation();
        (new \ReflectionProperty(Conversation::class, 'lastActivityAt'))->setValue($conversation, null);
        (new \ReflectionProperty(Conversation::class, 'lastReadAt'))->setValue($conversation, new \DateTimeImmutable('-1 hour'));

        self::assertFalse($conversation->isUnread());
    }
}

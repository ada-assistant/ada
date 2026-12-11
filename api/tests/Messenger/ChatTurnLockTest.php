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

namespace App\Tests\Messenger;

use App\Messenger\ChatTurnLock;
use PHPUnit\Framework\Attributes\Group;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Lock\LockFactory;
use Zenstruck\Foundry\Attribute\ResetDatabase;

#[Group('postgres')]
#[ResetDatabase]
final class ChatTurnLockTest extends KernelTestCase
{
    public function testASecondWorkerCannotTakeAHeldKey(): void
    {
        [$first, $second] = $this->twoWorkers();

        self::assertTrue($first->acquire(['chat-turn.conversation.1']));
        self::assertFalse($second->acquire(['chat-turn.conversation.1']));

        $first->release();

        self::assertTrue($second->acquire(['chat-turn.conversation.1']));
    }

    public function testAcquisitionIsAllOrNothing(): void
    {
        [$first, $second] = $this->twoWorkers();
        $first->acquire(['chat-turn.device-session.9']);

        // the conversation key is free but the session's is not: nothing may stay taken
        self::assertFalse($second->acquire(['chat-turn.conversation.2', 'chat-turn.device-session.9']));

        [$third] = $this->twoWorkers();
        self::assertTrue($third->acquire(['chat-turn.conversation.2']));
    }

    public function testDifferentConversationsDoNotBlockEachOther(): void
    {
        [$first, $second] = $this->twoWorkers();

        self::assertTrue($first->acquire(['chat-turn.conversation.1']));
        self::assertTrue($second->acquire(['chat-turn.conversation.2']));
    }

    public function testResetReleasesWhatWasHeld(): void
    {
        [$first, $second] = $this->twoWorkers();
        $first->acquire(['chat-turn.conversation.1']);

        // the services resetter runs between two messages of a worker
        $first->reset();

        self::assertTrue($second->acquire(['chat-turn.conversation.1']));
    }

    public function testRefreshWithNothingHeldIsHarmless(): void
    {
        [$first] = $this->twoWorkers();

        $first->refresh();

        self::assertTrue($first->acquire(['chat-turn.conversation.1']));
        $first->refresh();
    }

    /**
     * @return array{0: ChatTurnLock, 1: ChatTurnLock}
     */
    private function twoWorkers(): array
    {
        $factory = self::getContainer()->get('app.chat_turn_lock_factory');
        self::assertInstanceOf(LockFactory::class, $factory);

        // the real DoctrineDbalStore: the table is what two processes share
        return [new ChatTurnLock($factory, new NullLogger()), new ChatTurnLock($factory, new NullLogger())];
    }
}

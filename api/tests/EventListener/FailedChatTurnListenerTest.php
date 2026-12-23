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

namespace App\Tests\EventListener;

use App\EventListener\FailedChatTurnListener;
use App\Factory\ChatMessageFactory;
use App\Factory\ConversationFactory;
use App\Message\PurgeOldNotifications;
use App\Message\UserMessage;
use App\Repository\ChatMessageRepository;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Event\WorkerMessageFailedEvent;
use Zenstruck\Foundry\Attribute\ResetDatabase;

#[ResetDatabase]
final class FailedChatTurnListenerTest extends KernelTestCase
{
    public function testAQuestionLeftWithoutAnswerGetsAnErrorLineOnce(): void
    {
        $conversation = ConversationFactory::createOne();
        ChatMessageFactory::createOne(['conversation' => $conversation, 'role' => 'user']);
        $listener = self::getContainer()->get(FailedChatTurnListener::class);
        $event = new WorkerMessageFailedEvent(new Envelope(new UserMessage('hi', (int) $conversation->getId())), 'chat', new \RuntimeException('boom'));

        $listener($event);
        $listener($event);

        $rows = self::getContainer()->get(ChatMessageRepository::class)->findBy(['conversation' => $conversation->getId()], ['id' => 'ASC']);
        self::assertCount(2, $rows);
        self::assertTrue($rows[1]->isError());
    }

    public function testAnotherMessageIsNoneOfItsBusiness(): void
    {
        $conversation = ConversationFactory::createOne();
        ChatMessageFactory::createOne(['conversation' => $conversation, 'role' => 'user']);

        self::getContainer()->get(FailedChatTurnListener::class)(new WorkerMessageFailedEvent(new Envelope(new PurgeOldNotifications()), 'background', new \RuntimeException('boom')));

        self::assertCount(1, self::getContainer()->get(ChatMessageRepository::class)->findBy(['conversation' => $conversation->getId()]));
    }
}

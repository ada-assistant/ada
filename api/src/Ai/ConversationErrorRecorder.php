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

namespace App\Ai;

use App\Entity\ChatMessage;
use App\Entity\Conversation;
use App\Mercure\ConversationEventPublisher;
use App\Mercure\UserEventPublisher;
use App\Repository\ConversationRepository;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\AI\Platform\Message\Role;

final readonly class ConversationErrorRecorder
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private ConversationRepository $conversationRepository,
        private LoggerInterface $logger,
        private ConversationEventPublisher $streamPublisher,
        private UserEventPublisher $userEvents,
    ) {
    }

    public function record(Conversation $conversation, string $message): void
    {
        if (!$this->entityManager->isOpen()) {
            $this->logger->error('Cannot persist error message: EntityManager is closed.', [
                'conversation_id' => $conversation->getId(),
            ]);

            return;
        }

        try {
            $chatMessage = (new ChatMessage())
                ->setConversation($conversation)
                ->setRole(Role::Assistant->value)
                ->setContent($message)
                ->setError(true);
            $this->entityManager->persist($chatMessage);
            $unarchived = $conversation->markActivity($chatMessage->getCreatedAt());
            $conversationId = $conversation->getId();
            if (null !== $conversationId) {
                $this->conversationRepository->flushLocked($conversationId);
            } else {
                $this->entityManager->flush();
            }
            if ($unarchived) {
                $this->userEvents->conversationUpdated($conversation);
            }

            $owner = $conversation->getOwner();
            if (null !== $owner && null !== $conversationId) {
                // same reasoning as ConversationRunner::publishTurnComplete() — an error row is
                // user-visible content too, and owes the same read-mark proof
                $this->streamPublisher->publishTurnComplete($owner->getId(), $conversationId);
            }
        } catch (\Throwable $e) {
            $this->logger->error('Failed to persist error message.', [
                'exception' => $e,
                'conversation_id' => $conversation->getId(),
            ]);
        }
    }
}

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

namespace App\EventListener;

use App\Ai\ConversationErrorRecorder;
use App\Message\UserMessage;
use App\Repository\ChatMessageRepository;
use App\Repository\ConversationRepository;
use Psr\Log\LoggerInterface;
use Symfony\AI\Platform\Message\Role;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\Messenger\Event\WorkerMessageFailedEvent;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * A turn that fails outside the runner's own error handling goes to the failure queue, which only
 * its administrator sees and never replays: without a line in the conversation, its owner would wait
 * for an answer that is not coming, with no "Retry" to press.
 */
#[AsEventListener]
final readonly class FailedChatTurnListener
{
    public function __construct(
        private ConversationRepository $conversations,
        private ChatMessageRepository $messages,
        private ConversationErrorRecorder $recorder,
        private TranslatorInterface $translator,
        private LoggerInterface $logger,
    ) {
    }

    public function __invoke(WorkerMessageFailedEvent $event): void
    {
        $message = $event->getEnvelope()->getMessage();
        if (!$message instanceof UserMessage || $event->willRetry()) {
            return;
        }

        try {
            $conversation = $this->conversations->find($message->conversationId);
            // only while the question is still the last line: an answer or an error may already be there
            if (null === $conversation || Role::User->value !== $this->messages->findOneBy(['conversation' => $conversation], ['id' => 'DESC'])?->getRole()) {
                return;
            }

            $this->recorder->record($conversation, $this->translator->trans('chat.turn_failed', locale: $conversation->getOwner()?->getLocale()));
        } catch (\Throwable $e) {
            $this->logger->error('A failed turn could not be written in its conversation.', ['exception' => $e, 'conversation_id' => $message->conversationId]);
        }
    }
}

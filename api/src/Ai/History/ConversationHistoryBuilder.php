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

namespace App\Ai\History;

use App\Ai\Multimodal\UserMessageComposer;
use App\Entity\Conversation;
use App\Repository\ChatMessageRepository;
use App\Repository\MessageAttachmentRepository;
use Symfony\AI\Platform\Message\Message;
use Symfony\AI\Platform\Message\MessageInterface;
use Symfony\AI\Platform\Message\Role;

final readonly class ConversationHistoryBuilder
{
    public function __construct(
        private ChatMessageRepository $chatMessageRepository,
        private MessageAttachmentRepository $attachmentRepository,
    ) {
    }

    /**
     * @return list<MessageInterface>
     */
    public function buildWindow(Conversation $conversation): array
    {
        $afterId = $conversation->getSummarizedUntilId() ?? 0;
        $chatMessages = $this->chatMessageRepository->findNonErrorAfterId($conversation, $afterId);

        $attachments = $this->attachmentRepository->findByMessages($chatMessages);

        $messages = [];
        foreach ($chatMessages as $chatMessage) {
            $role = Role::from((string) $chatMessage->getRole());
            $content = (string) $chatMessage->getContent();

            // an empty assistant turn (e.g. a reasoning-only turn with no visible answer,
            // see AssistantStreamer) has nothing to replay, and some providers reject a
            // null/empty assistant message outright — skip it rather than poisoning every
            // later turn of the conversation with a permanent 400
            if (Role::Assistant === $role && '' === $content) {
                continue;
            }

            $message = match ($role) {
                Role::System => Message::forSystem($content),
                Role::Assistant => Message::ofAssistant($content),
                // a document is replayed as text with its message, an image never is (cost, and a stable prefix)
                Role::User => Message::ofUser(UserMessageComposer::textWithDocuments($chatMessage->getAttributedContent(), $attachments[$chatMessage->getId() ?? 0] ?? [])),
                default => null,
            };

            if (null !== $message) {
                $messages[] = $message;
            }
        }

        // summary already ends with the previous assistant turn; a leading assistant row is noise
        while ([] !== $messages && Role::Assistant === $messages[0]->getRole()) {
            array_shift($messages);
        }

        // the current turn, re-appended multimodally by the caller
        if ([] !== $messages && Role::User === $messages[\count($messages) - 1]->getRole()) {
            array_pop($messages);
        }

        return $messages;
    }
}

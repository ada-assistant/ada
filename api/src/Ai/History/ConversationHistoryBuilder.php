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
use App\Entity\ChatMessage;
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
        private ?ToolRoundReplayPolicy $replayPolicy = null,
    ) {
    }

    /**
     * @param ChatMessage|null $except a row left out, as if it had not been written
     *
     * @return list<MessageInterface>
     */
    public function buildWindow(Conversation $conversation, ?ChatMessage $except = null): array
    {
        $afterId = $conversation->getSummarizedUntilId() ?? 0;
        $chatMessages = $this->chatMessageRepository->findNonErrorAfterId($conversation, $afterId);
        // the answer a resumed turn replaces: its calls come back as the turn itself (ApprovalResumption)
        if (null !== $except) {
            $chatMessages = array_values(array_filter($chatMessages, static fn (ChatMessage $row): bool => $row !== $except));
        }

        $attachments = $this->attachmentRepository->findByMessages($chatMessages);

        // one group per row: an answer replayed with its tool rounds is several messages that stand or fall together
        $groups = [];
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

            $group = match ($role) {
                Role::System => [Message::forSystem($content)],
                Role::Assistant => [...$this->toolRounds($chatMessage, $conversation), Message::ofAssistant($content)],
                // a document is replayed as text with its message, an image never is (cost, and a stable prefix)
                Role::User => [Message::ofUser(UserMessageComposer::textWithDocuments($chatMessage->getModelContent(), $attachments[$chatMessage->getId() ?? 0] ?? []))],
                default => null,
            };

            if (null !== $group) {
                $groups[] = [$role, $group];
            }
        }

        // summary already ends with the previous assistant turn; a leading assistant row is noise
        while ([] !== $groups && Role::Assistant === $groups[0][0]) {
            array_shift($groups);
        }

        // the current turn, re-appended multimodally by the caller
        if ([] !== $groups && Role::User === $groups[\count($groups) - 1][0]) {
            array_pop($groups);
        }

        return array_merge(...array_column($groups, 1));
    }

    /**
     * @return list<MessageInterface> the calls of the turn and their results, empty when it made none or they may not be replayed
     */
    private function toolRounds(ChatMessage $row, Conversation $conversation): array
    {
        $rounds = ToolRounds::decode($row->getToolRounds());

        return [] !== $rounds && true === $this->replayPolicy?->allows($row, $conversation)
            ? ToolRounds::toMessages($rounds, ToolRounds::decodeSources($row->getToolRounds()))
            : [];
    }
}

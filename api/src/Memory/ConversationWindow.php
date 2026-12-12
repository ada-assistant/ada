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

namespace App\Memory;

use App\Entity\ChatMessage;
use App\Entity\Conversation;
use App\Repository\ChatMessageRepository;

/**
 * A slice of a conversation as the memory passes read it. The per-message caps are asymmetric on
 * purpose — the facts are in what the user writes, and the prompt only reads the assistant's lines to
 * disambiguate. At a shared cap, a chatty assistant ate the whole budget and evicted the very
 * messages these passes exist to mine.
 */
final readonly class ConversationWindow
{
    public const int MAX_MESSAGES = 40;
    public const int MAX_CHARS_PER_USER_MESSAGE = 2_000;
    public const int MAX_CHARS_PER_ASSISTANT_MESSAGE = 400;
    public const int MAX_CHARS = 12_000;

    public function __construct(
        private ChatMessageRepository $chatMessageRepository,
        private TranscriptRenderer $transcriptRenderer,
    ) {
    }

    /**
     * Greedy selection rather than a substring of the rendered whole: truncating the final string
     * would drop the tail while still marking its ids consolidated — silent data loss. What does not
     * fit keeps its place and comes back the next night.
     *
     * @return array{string, int|null, \DateTimeImmutable|null} rendered transcript, the id of the last message it covers and that message's date
     */
    public function window(Conversation $conversation, int $since): array
    {
        $messages = $this->chatMessageRepository->findNonErrorAfterId($conversation, $since);

        /** @var list<ChatMessage> $selected */
        $selected = [];
        $chars = 0;
        $untilId = null;
        $observedAt = null;

        foreach ($messages as $message) {
            if (\count($selected) >= self::MAX_MESSAGES) {
                break;
            }

            // through the renderer, never re-derived here: see TranscriptRenderer::lengthOf()
            $length = $this->transcriptRenderer->lengthOf(
                $message,
                self::MAX_CHARS_PER_USER_MESSAGE,
                self::MAX_CHARS_PER_ASSISTANT_MESSAGE,
            );

            if ([] !== $selected && $chars + $length > self::MAX_CHARS) {
                break;
            }

            $selected[] = $message;
            $chars += $length;
            $untilId = (int) $message->getId();
            $observedAt = $message->getCreatedAt() ?? $observedAt;
        }

        if ([] === $selected) {
            return ['', null, null];
        }

        return [
            $this->transcriptRenderer->render(
                $selected,
                self::MAX_CHARS_PER_USER_MESSAGE,
                self::MAX_CHARS_PER_ASSISTANT_MESSAGE,
            ),
            $untilId,
            $observedAt,
        ];
    }

    /**
     * The end of a conversation, what a pass that reads many of them together needs: the latest
     * messages that fit $maxChars, oldest first.
     *
     * @return array{string, \DateTimeImmutable|null} rendered transcript and the date of its last message
     */
    public function recent(Conversation $conversation, int $maxChars): array
    {
        /** @var list<ChatMessage> $selected */
        $selected = [];
        $chars = 0;

        foreach (array_reverse($this->chatMessageRepository->findNonErrorAfterId($conversation, 0)) as $message) {
            $length = $this->transcriptRenderer->lengthOf($message, self::MAX_CHARS_PER_USER_MESSAGE, self::MAX_CHARS_PER_ASSISTANT_MESSAGE);

            if ([] !== $selected && $chars + $length > $maxChars) {
                break;
            }

            array_unshift($selected, $message);
            $chars += $length;
        }

        if ([] === $selected) {
            return ['', null];
        }

        return [
            $this->transcriptRenderer->render($selected, self::MAX_CHARS_PER_USER_MESSAGE, self::MAX_CHARS_PER_ASSISTANT_MESSAGE),
            $selected[\count($selected) - 1]->getCreatedAt(),
        ];
    }
}

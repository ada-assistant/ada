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

namespace App\Tool\Conversation;

use App\Ai\ConversationContext;
use App\Entity\ChatMessage;
use App\Entity\Conversation;
use App\Entity\User;
use App\Enum\PrivacyLevel;
use App\Privacy\PrivacyPolicy;
use App\Repository\ChatMessageRepository;
use App\Repository\ConversationRepository;

/**
 * What the two conversation tools share: whose conversations they may open, and how much of one fits
 * in an answer. A conversation is the owner's private content: a public tier reads none of it.
 */
final readonly class ConversationRecall
{
    public const int SEARCH_LIMIT = 10;
    private const int SNIPPET_CHARS = 200;
    private const int MESSAGE_CHARS = 2_000;
    private const int PAGE_CHARS = 12_000;

    public function __construct(
        private ConversationContext $conversationContext,
        private PrivacyPolicy $privacyPolicy,
        private ConversationRepository $conversations,
        private ChatMessageRepository $messages,
    ) {
    }

    public function mayRead(): bool
    {
        return \in_array(PrivacyLevel::PRIVATE, $this->privacyPolicy->readableLevels(), true);
    }

    /**
     * @return list<array{id: string, title: string, last_activity: string, snippet: string|null}>
     */
    public function search(string $query): array
    {
        $query = trim($query);
        $results = [];

        foreach ($this->conversations->searchForAssistant($this->owner(), $query, $this->conversationContext->get(), self::SEARCH_LIMIT) as $conversation) {
            $match = '' === $query ? null : $this->messages->findFirstMatching($conversation, $query);

            $results[] = [
                'id' => $conversation->getUuid()->toRfc4122(),
                'title' => (string) $conversation->getTitle(),
                'last_activity' => $conversation->getLastActivityAt()?->format('Y-m-d') ?? '',
                'snippet' => null === $match ? null : $this->snippet((string) $match->getContent(), $query),
            ];
        }

        return $results;
    }

    /**
     * @return array{title: string, last_activity: string, page: int, pages: int, messages: list<array{role: string, at: string, text: string}>}|null null when there is no such conversation among the owner's
     */
    public function page(string $id, int $page): ?array
    {
        $conversation = $this->conversations->findOneForAssistant($this->owner(), $id, $this->conversationContext->get());
        if (!$conversation instanceof Conversation) {
            return null;
        }

        $pages = [[]];
        $size = 0;
        foreach ($this->messages->findNonErrorAfterId($conversation, 0) as $message) {
            if (!\in_array($message->getRole(), ['user', 'assistant'], true) || '' === trim((string) $message->getContent())) {
                continue;
            }

            $entry = $this->entry($message);
            $length = mb_strlen($entry['text']);
            if ($size > 0 && $size + $length > self::PAGE_CHARS) {
                $pages[] = [];
                $size = 0;
            }
            $pages[array_key_last($pages)][] = $entry;
            $size += $length;
        }

        $page = max(1, min($page, \count($pages)));

        return [
            'title' => (string) $conversation->getTitle(),
            'last_activity' => $conversation->getLastActivityAt()?->format('Y-m-d') ?? '',
            'page' => $page,
            'pages' => \count($pages),
            'messages' => $pages[$page - 1],
        ];
    }

    private function owner(): User
    {
        return $this->conversationContext->requireOwner();
    }

    /**
     * @return array{role: string, at: string, text: string}
     */
    private function entry(ChatMessage $message): array
    {
        $text = (string) $message->getContent();

        return [
            'role' => (string) $message->getRole(),
            'at' => $message->getCreatedAt()?->format('Y-m-d H:i') ?? '',
            'text' => mb_strlen($text) > self::MESSAGE_CHARS ? mb_substr($text, 0, self::MESSAGE_CHARS).'…' : $text,
        ];
    }

    private function snippet(string $text, string $query): string
    {
        $text = (string) preg_replace('/\s+/u', ' ', $text);
        $at = mb_stripos($text, $query) ?: 0;
        $start = max(0, $at - intdiv(self::SNIPPET_CHARS - mb_strlen($query), 2));
        $cut = mb_substr($text, $start, self::SNIPPET_CHARS);

        return ($start > 0 ? '…' : '').$cut.($start + self::SNIPPET_CHARS < mb_strlen($text) ? '…' : '');
    }
}

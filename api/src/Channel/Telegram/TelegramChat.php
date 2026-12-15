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

namespace App\Channel\Telegram;

use App\Channel\ThreadRef;

/**
 * What a thread key means on Telegram: the chat, and its topic when the chat has topics
 * (`chatId` or `chatId:topicId`). A private chat without topics is one endless thread.
 */
final readonly class TelegramChat
{
    private function __construct(
        public int $chatId,
        public ?int $topicId,
    ) {
    }

    public static function key(int $chatId, ?int $topicId = null): string
    {
        return null === $topicId ? (string) $chatId : $chatId.':'.$topicId;
    }

    public static function of(ThreadRef $thread): self
    {
        $parts = explode(':', $thread->key, 2);

        return new self((int) $parts[0], isset($parts[1]) ? (int) $parts[1] : null);
    }

    /**
     * @param array<string, mixed> $parameters
     *
     * @return array<string, mixed> with the chat, and the topic when there is one
     */
    public function addressed(array $parameters = []): array
    {
        return ['chat_id' => $this->chatId] + (null === $this->topicId ? [] : ['message_thread_id' => $this->topicId]) + $parameters;
    }
}

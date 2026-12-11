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

use App\Entity\Conversation;
use App\Entity\User;
use Symfony\Contracts\Service\ResetInterface;

class ConversationContext implements ResetInterface
{
    private ?Conversation $conversation = null;

    public function set(Conversation $conversation): void
    {
        $this->conversation = $conversation;
    }

    public function get(): ?Conversation
    {
        return $this->conversation;
    }

    /**
     * @throws \RuntimeException when no conversation is set in the current context
     */
    public function requireConversation(): Conversation
    {
        if (null === $this->conversation) {
            throw new \RuntimeException('No conversation in the current context.');
        }

        return $this->conversation;
    }

    /**
     * @throws \RuntimeException when the current conversation has no authenticated owner
     */
    public function requireOwner(): User
    {
        $owner = $this->conversation?->getOwner();

        if (!$owner instanceof User) {
            throw new \RuntimeException('No authenticated user in the current conversation context.');
        }

        return $owner;
    }

    public function reset(): void
    {
        $this->conversation = null;
    }
}

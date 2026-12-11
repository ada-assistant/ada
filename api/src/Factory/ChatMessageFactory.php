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

namespace App\Factory;

use App\Entity\ChatMessage;
use Symfony\AI\Platform\Message\Role;
use Zenstruck\Foundry\Persistence\PersistentObjectFactory;

/**
 * @extends PersistentObjectFactory<ChatMessage>
 */
final class ChatMessageFactory extends PersistentObjectFactory
{
    public static function class(): string
    {
        return ChatMessage::class;
    }

    protected function defaults(): array
    {
        return [
            'conversation' => ConversationFactory::new(),
            'role' => Role::User->value,
            'content' => self::faker()->sentence(),
            'reasoning' => null,
            'error' => false,
            'sources' => null,
        ];
    }

    public function user(): static
    {
        return $this->with(['role' => Role::User->value]);
    }

    public function assistant(): static
    {
        return $this->with(['role' => Role::Assistant->value]);
    }

    public function errored(): static
    {
        return $this->with(['role' => Role::Assistant->value, 'error' => true]);
    }

    protected function initialize(): static
    {
        return $this;
    }
}

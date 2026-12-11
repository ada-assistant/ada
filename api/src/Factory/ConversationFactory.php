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

use App\Entity\Conversation;
use App\Entity\Project;
use App\Enum\ConversationType;
use Zenstruck\Foundry\Persistence\PersistentObjectFactory;

/**
 * @extends PersistentObjectFactory<Conversation>
 */
final class ConversationFactory extends PersistentObjectFactory
{
    public static function class(): string
    {
        return Conversation::class;
    }

    protected function defaults(): array
    {
        return [
            'owner' => UserFactory::new(),
            'type' => ConversationType::CHAT,
            'model' => null,
            'reasoning' => null,
        ];
    }

    public function scheduled(): static
    {
        return $this->with(['type' => ConversationType::SCHEDULED]);
    }

    public function favorite(): static
    {
        return $this->with(['favorite' => true]);
    }

    public function project(Project $project): static
    {
        return $this->with(['project' => $project]);
    }

    protected function initialize(): static
    {
        return $this;
    }
}

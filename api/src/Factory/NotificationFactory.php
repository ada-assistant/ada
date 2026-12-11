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

use App\Entity\Notification;
use App\Enum\NotificationKind;
use Zenstruck\Foundry\Object\Instantiator;
use Zenstruck\Foundry\Persistence\PersistentObjectFactory;

/**
 * @extends PersistentObjectFactory<Notification>
 */
final class NotificationFactory extends PersistentObjectFactory
{
    public static function class(): string
    {
        return Notification::class;
    }

    protected function defaults(): array
    {
        return [
            'owner' => UserFactory::new(),
            'kind' => NotificationKind::AGENT_NOTICE,
            'title' => self::faker()->sentence(4),
        ];
    }

    protected function initialize(): static
    {
        // readAt and createdAt have no setter: only a targeted UPDATE moves them
        return $this->instantiateWith(Instantiator::withConstructor()->alwaysForce());
    }
}

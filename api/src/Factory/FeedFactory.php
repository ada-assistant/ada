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

use App\Entity\Feed;
use Zenstruck\Foundry\Persistence\PersistentObjectFactory;

/**
 * @extends PersistentObjectFactory<Feed>
 */
final class FeedFactory extends PersistentObjectFactory
{
    public static function class(): string
    {
        return Feed::class;
    }

    protected function defaults(): array
    {
        return [
            'owner' => UserFactory::new(),
            'label' => self::faker()->words(2, true),
            'url' => self::faker()->url().'/feed.xml',
        ];
    }

    protected function initialize(): static
    {
        return $this;
    }
}

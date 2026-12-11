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

use App\Entity\McpConnector;
use Zenstruck\Foundry\Persistence\PersistentObjectFactory;

/**
 * @extends PersistentObjectFactory<McpConnector>
 */
final class McpConnectorFactory extends PersistentObjectFactory
{
    public static function class(): string
    {
        return McpConnector::class;
    }

    protected function defaults(): array
    {
        return [
            'owner' => UserFactory::new(),
            'label' => self::faker()->words(2, true),
            'slug' => strtolower(self::faker()->unique()->word()),
            'url' => self::faker()->url(),
        ];
    }
}

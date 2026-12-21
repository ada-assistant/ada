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

namespace App\Tests\Double;

use App\Config\AdaConfig;
use App\Config\InstanceConfigStore;

/**
 * A configuration held in memory, for a unit test that builds one collaborator by hand.
 */
final class StaticConfigStore extends InstanceConfigStore
{
    /**
     * @param array<string, mixed> $document
     */
    // no parent::__construct(): nothing here touches the database
    public function __construct(private array $document = [])
    {
    }

    public function current(): AdaConfig
    {
        return AdaConfig::fromArray($this->document);
    }

    public function revision(): int
    {
        return 0;
    }
}

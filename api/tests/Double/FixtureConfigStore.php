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

use App\Config\InstanceConfigStore;

/**
 * The real store, on an instance whose "never configured" state is config.test.json: the suite
 * gets its tiers, its SSO provider and its fake messaging app without a row in the database, and a
 * test that saves a configuration goes through the real path from there on.
 */
final class FixtureConfigStore extends InstanceConfigStore
{
    public const string FILE = __DIR__.'/../../../config.test.json';

    protected function initialDocument(): array
    {
        return json_decode((string) file_get_contents(self::FILE), true, flags: \JSON_THROW_ON_ERROR);
    }
}

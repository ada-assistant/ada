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
use App\Entity\User;

/**
 * The real store, on an instance whose "never configured" state is config.test.json: the suite
 * gets its tiers, its SSO provider and its fake messaging app without a row in the database, and a
 * test that saves a configuration goes through the real path from there on.
 */
final class FixtureConfigStore extends InstanceConfigStore
{
    public const string FILE = __DIR__.'/../../../config.test.json';

    // static: a test that saves goes on through several kernels (one per request)
    private static bool $saved = false;

    public function save(#[\SensitiveParameter] array $document, int $expectedRevision, ?User $by = null): void
    {
        self::$saved = true;

        parent::save($document, $expectedRevision, $by);
    }

    protected function initialDocument(): array
    {
        return json_decode((string) file_get_contents(self::FILE), true, flags: \JSON_THROW_ON_ERROR);
    }

    /**
     * Until a test saves, the database is not even opened: a kernel test that only reads the
     * configuration would otherwise hold the SQLite file open before Foundry recreates it for the
     * first test that needs a database, and two handles on two generations of that file corrupt it.
     */
    protected function readRow(): array|false
    {
        return self::$saved ? parent::readRow() : false;
    }
}

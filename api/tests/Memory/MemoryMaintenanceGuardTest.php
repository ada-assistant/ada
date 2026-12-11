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

namespace App\Tests\Memory;

use App\Memory\MemoryMaintenanceGuard;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;

final class MemoryMaintenanceGuardTest extends TestCase
{
    public function testAClaimedUserCannotBeClaimedAgainUntilReleased(): void
    {
        $guard = new MemoryMaintenanceGuard(new ArrayAdapter());

        self::assertTrue($guard->claim(1));
        self::assertFalse($guard->claim(1));
        self::assertTrue($guard->claim(2), 'another user is independent');

        $guard->release(1);

        self::assertTrue($guard->claim(1));
    }
}

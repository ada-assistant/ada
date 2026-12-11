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

namespace App\Tests\Entity;

use App\Entity\User;
use App\Enum\NotificationEmailPreference;
use PHPUnit\Framework\TestCase;

final class UserPreferencesTest extends TestCase
{
    public function testTimezoneIsUnknownByDefault(): void
    {
        self::assertNull((new User())->getTimezone());
    }

    public function testTimezoneCanBeSetAndReset(): void
    {
        $user = (new User())->setTimezone('Europe/Paris');
        self::assertSame('Europe/Paris', $user->getTimezone());

        $user->setTimezone(null);
        self::assertNull($user->getTimezone());
    }

    public function testNotificationEmailDefaultsToFallback(): void
    {
        $user = new User();
        self::assertSame(NotificationEmailPreference::FALLBACK, $user->getNotificationEmail());

        $user->setNotificationEmail(NotificationEmailPreference::NEVER);
        self::assertSame(NotificationEmailPreference::NEVER, $user->getNotificationEmail());
    }
}

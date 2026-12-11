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

namespace App\Tests\Factory;

use App\Factory\UserFactory;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Zenstruck\Foundry\Attribute\ResetDatabase;

#[ResetDatabase]
final class UserFactoryTest extends KernelTestCase
{
    public function testUserIsPersistedWithHashedPassword(): void
    {
        $user = UserFactory::createOne(['email' => 'test@example.com', 'password' => 'plain']);

        self::assertNotNull($user->getId());
        self::assertSame('test@example.com', $user->getUserIdentifier());
        self::assertNotSame('plain', $user->getPassword());
        self::assertStringStartsWith('$', (string) $user->getPassword());
    }

    public function testSsoOnlyUserHasNoPassword(): void
    {
        $user = UserFactory::new()->ssoOnly()->create(['email' => 'sso@example.com']);

        self::assertNull($user->getPassword());
        self::assertFalse($user->hasPassword());
    }

    public function testDevAccountAttributes(): void
    {
        $user = UserFactory::createOne([
            'email' => 'dev@ada.ai',
            'password' => 'password',
        ]);

        self::assertContains('ROLE_USER', $user->getRoles());
        self::assertFalse($user->isBlocked());
    }
}

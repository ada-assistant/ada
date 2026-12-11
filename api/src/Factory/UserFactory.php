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

use App\Entity\User;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Zenstruck\Foundry\Persistence\PersistentObjectFactory;

/**
 * @extends PersistentObjectFactory<User>
 */
final class UserFactory extends PersistentObjectFactory
{
    public function __construct(
        private readonly UserPasswordHasherInterface $hasher,
    ) {
        parent::__construct();
    }

    public static function class(): string
    {
        return User::class;
    }

    protected function defaults(): array
    {
        return [
            'email' => self::faker()->unique()->safeEmail(),
            'firstName' => self::faker()->firstName(),
            'lastName' => self::faker()->lastName(),
            'roles' => ['ROLE_USER'],
            'isBlocked' => false,
            'password' => 'password',
            'inputTokenQuota' => 5000000,
            'outputTokenQuota' => 1000000,
        ];
    }

    public function ssoOnly(): static
    {
        return $this->with(['password' => '']);
    }

    protected function initialize(): static
    {
        return $this->afterInstantiate(function (User $user): void {
            $plain = $user->getPassword() ?? 'password';
            // an empty password is the factory's way to say "no password" (ssoOnly())
            $user->setPassword('' === $plain ? null : $this->hasher->hashPassword($user, $plain));
        });
    }
}

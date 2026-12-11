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

namespace App\Tests\Security\Webauthn;

use App\Entity\User;
use App\Repository\UserRepository;
use App\Security\Webauthn\PublicKeyCredentialUserEntityRepository;
use PHPUnit\Framework\TestCase;

/**
 * WebauthnAuthenticator resolves the UserBadge with $userEntity->name, which is then looked up
 * by app_user_provider (indexed by email) — the two MUST stay byte-for-byte in sync.
 */
final class PublicKeyCredentialUserEntityRepositoryTest extends TestCase
{
    public function testFindOneByUsernameMatchesOnEmailAndUsesTheEmailAsTheEntityName(): void
    {
        $user = $this->user(42, 'alice@example.com');

        $userRepository = $this->createMock(UserRepository::class);
        $userRepository->expects(self::once())->method('findOneByEmail')->with('alice@example.com')->willReturn($user);

        $repository = new PublicKeyCredentialUserEntityRepository($userRepository);
        $entity = $repository->findOneByUsername('alice@example.com');

        self::assertNotNull($entity);
        self::assertSame('alice@example.com', $entity->name);
        self::assertSame('42', $entity->id);
    }

    public function testFindOneByUsernameReturnsNullWhenNoUserMatches(): void
    {
        $userRepository = $this->createMock(UserRepository::class);
        $userRepository->expects(self::once())->method('findOneByEmail')->willReturn(null);

        $repository = new PublicKeyCredentialUserEntityRepository($userRepository);

        self::assertNull($repository->findOneByUsername('nobody@example.com'));
    }

    public function testFindOneByUserHandleResolvesANumericHandle(): void
    {
        $user = $this->user(7, 'bob@example.com');

        $userRepository = $this->createMock(UserRepository::class);
        $userRepository->expects(self::once())->method('find')->with(7)->willReturn($user);

        $repository = new PublicKeyCredentialUserEntityRepository($userRepository);
        $entity = $repository->findOneByUserHandle('7');

        self::assertNotNull($entity);
        self::assertSame('bob@example.com', $entity->name);
        self::assertSame('7', $entity->id);
    }

    public function testFindOneByUserHandleRejectsANonNumericHandleWithoutQueryingTheDatabase(): void
    {
        $userRepository = $this->createMock(UserRepository::class);
        $userRepository->expects(self::never())->method('find');

        $repository = new PublicKeyCredentialUserEntityRepository($userRepository);

        self::assertNull($repository->findOneByUserHandle('not-a-number'));
    }

    private function user(int $id, string $email): User
    {
        $user = new User();
        $user->setEmail($email);
        $user->setPassword('hashed');

        $reflection = new \ReflectionProperty(User::class, 'id');
        $reflection->setValue($user, $id);

        return $user;
    }
}

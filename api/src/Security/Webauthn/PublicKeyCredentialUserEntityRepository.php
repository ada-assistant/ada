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

namespace App\Security\Webauthn;

use App\Repository\UserRepository;
use Webauthn\Bundle\Repository\PublicKeyCredentialUserEntityRepositoryInterface;
use Webauthn\PublicKeyCredentialUserEntity;

// intentionally does NOT implement CanRegisterUserEntity/CanGenerateUserEntity: Ada creates
// accounts only through the administration (and `ada:admin:create`), so a stray sign-up ceremony fails loudly (HTTP 501)
// instead of silently creating a user.
final readonly class PublicKeyCredentialUserEntityRepository implements PublicKeyCredentialUserEntityRepositoryInterface
{
    public function __construct(
        private UserRepository $userRepository,
    ) {
    }

    public function findOneByUsername(string $username): ?PublicKeyCredentialUserEntity
    {
        $user = $this->userRepository->findOneByEmail($username);

        return null !== $user ? $this->toUserEntity($user->getEmail() ?? '', $user->getId() ?? 0, $user->getFullName() ?: ($user->getEmail() ?? '')) : null;
    }

    public function findOneByUserHandle(string $userHandle): ?PublicKeyCredentialUserEntity
    {
        if (!ctype_digit($userHandle)) {
            return null;
        }

        $user = $this->userRepository->find((int) $userHandle);
        if (null === $user) {
            return null;
        }

        return $this->toUserEntity($user->getEmail() ?? '', $user->getId() ?? 0, $user->getFullName() ?: ($user->getEmail() ?? ''));
    }

    private function toUserEntity(string $email, int $id, string $displayName): PublicKeyCredentialUserEntity
    {
        // WebauthnAuthenticator resolves the UserBadge with $userEntity->name, which
        // app_user_provider then looks up by email — the two MUST stay in lockstep.
        return PublicKeyCredentialUserEntity::create($email, (string) $id, $displayName);
    }
}

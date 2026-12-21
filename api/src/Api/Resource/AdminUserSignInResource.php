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

namespace App\Api\Resource;

use Symfony\Component\Serializer\Attribute\SerializedName;

/**
 * How an account signs in. Counts and names only: no hash, no secret, no recovery code.
 */
final readonly class AdminUserSignInResource
{
    /**
     * @param list<string> $sso ids of the SSO providers the account is attached to
     */
    public function __construct(
        #[SerializedName('has_password')]
        public bool $hasPassword,
        public int $passkeys,
        public bool $totp,
        public array $sso,
    ) {
    }
}

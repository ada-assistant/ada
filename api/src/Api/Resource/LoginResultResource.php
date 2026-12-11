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
 * The answer to a login: the signed-in user, or `two_factor` when the password was right and the
 * code of the authenticator app is still owed to `POST /api/web/login/totp`.
 */
final readonly class LoginResultResource
{
    public function __construct(
        public ?UserResource $user,
        #[SerializedName('two_factor')]
        public bool $twoFactor,
    ) {
    }
}

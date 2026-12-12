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

/**
 * What the account can confirm its identity with, so the re-authentication dialog opens without a request.
 */
final readonly class SignInMethodsResource
{
    /**
     * @param list<SsoProviderResource> $sso the attached identities whose provider is still configured
     */
    public function __construct(
        public bool $password,
        public bool $passkey,
        public array $sso,
    ) {
    }
}

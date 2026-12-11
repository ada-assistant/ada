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

namespace App\Security\Sso\Oidc;

/**
 * What the OIDC flow needs to talk to one provider.
 */
final readonly class OidcSettings
{
    /**
     * @param list<string> $scopes              "openid" is always asked
     * @param list<string> $idTokenAlgorithms   signature algorithms accepted for the ID token
     * @param bool         $allowPrivateNetwork an identity provider on the LAN is the usual self-hosted case, but a
     *                                          private address is refused unless the operator says it is theirs
     */
    public function __construct(
        public string $providerId,
        public string $issuer,
        public string $clientId,
        #[\SensitiveParameter]
        public string $clientSecret,
        public array $scopes = ['openid', 'email', 'profile'],
        public array $idTokenAlgorithms = ['RS256'],
        public bool $allowPrivateNetwork = false,
    ) {
    }
}

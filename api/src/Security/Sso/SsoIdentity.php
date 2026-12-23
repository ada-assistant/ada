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

namespace App\Security\Sso;

/**
 * What an identity provider vouches for. `$subject` is the stable identifier the provider gives the person:
 * the e-mail address is only a way to find an existing account, and only when the provider verified it.
 */
final readonly class SsoIdentity
{
    /**
     * @param list<string> $methods the "amr" of the sign-in (RFC 8176), empty when the provider says nothing
     * @param string|null  $issuer  who vouched for the subject, when the provider's configuration can change it
     */
    public function __construct(
        public string $provider,
        public string $subject,
        public ?string $email = null,
        public bool $emailVerified = false,
        public ?string $firstName = null,
        public ?string $lastName = null,
        public ?int $authTime = null,
        public array $methods = [],
        public ?string $issuer = null,
    ) {
    }
}

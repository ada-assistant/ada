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

use App\Security\Sso\SsoAccountPolicy;
use App\Security\Sso\SsoIdentity;
use App\Security\Sso\SsoProviderInterface;
use Symfony\Component\DependencyInjection\Attribute\Exclude;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Security\Http\Oidc\OidcDiscovery;

/**
 * One OpenID Connect identity provider declared under "sso" in the configuration (Authelia, Keycloak, Authentik…).
 * Everything protocol-related is `OidcFlow`.
 */
#[Exclude]
final readonly class OidcSsoProvider implements SsoProviderInterface
{
    public function __construct(
        private string $label,
        private OidcSettings $settings,
        private SsoAccountPolicy $accountPolicy,
        private OidcFlow $oidc,
    ) {
    }

    public function id(): string
    {
        return $this->settings->providerId;
    }

    public function label(): string
    {
        return $this->label;
    }

    public function icon(): string
    {
        return 'lucide:shield-check';
    }

    public function isConfigured(): bool
    {
        // the flow refuses an issuer that is not https (a loopback host aside): offering it would be a dead button
        return 1 === preg_match('#^https?://[^/\s]+#i', $this->settings->issuer)
            && OidcDiscovery::isSecureUrl($this->settings->issuer)
            && '' !== $this->settings->clientId
            && '' !== $this->settings->clientSecret;
    }

    public function accountPolicy(): SsoAccountPolicy
    {
        return $this->accountPolicy;
    }

    public function start(Request $request, bool $reauth): RedirectResponse
    {
        return $this->oidc->start($this->settings, $request, $reauth);
    }

    public function authenticate(Request $request, bool $reauth): SsoIdentity
    {
        return $this->oidc->authenticate($this->settings, $request, $reauth);
    }
}

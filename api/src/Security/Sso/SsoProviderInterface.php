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

use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;

/**
 * A way to sign in through an external identity provider. The core only knows the resulting SsoIdentity:
 * the protocol is the provider's business, and `Oidc\OidcSsoProvider` covers the OIDC ones of the configuration.
 */
#[AutoconfigureTag('app.sso_provider')]
interface SsoProviderInterface
{
    /** slug used in the URLs, `^[a-z0-9-]+$` */
    public function id(): string;

    public function label(): string;

    /** full Iconify name, a Lucide one: `lucide:shield-check` */
    public function icon(): string;

    /** a provider that is not set up is neither listed nor reachable */
    public function isConfigured(): bool;

    public function accountPolicy(): SsoAccountPolicy;

    /**
     * Sends the browser to the provider. `$reauth` asks it to prove the person is there now, whatever
     * session it already holds: what a sensitive action needs.
     *
     * @throws SsoException
     */
    public function start(Request $request, bool $reauth): RedirectResponse;

    /**
     * Reads the provider's answer on the callback request. `$reauth` is what `start()` was given: an answer
     * that does not prove a recent sign-in must be refused then.
     *
     * @throws SsoException a refusal or a failure, with a stable code the login page translates
     */
    public function authenticate(Request $request, bool $reauth): SsoIdentity;
}

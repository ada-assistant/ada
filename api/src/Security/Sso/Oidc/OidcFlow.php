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

use App\Http\AppUrl;
use App\Security\Sso\SsoException;
use App\Security\Sso\SsoIdentity;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Exception\AuthenticationException;
use Symfony\Component\Security\Core\User\InMemoryUserProvider;
use Symfony\Component\Security\Http\Authentication\AuthenticationFailureHandlerInterface;
use Symfony\Component\Security\Http\Authentication\AuthenticationSuccessHandlerInterface;
use Symfony\Component\Security\Http\Authenticator\Oidc\OidcClient;
use Symfony\Component\Security\Http\Authenticator\Oidc\OidcIdToken;
use Symfony\Component\Security\Http\Authenticator\Oidc\OidcSignatureVerifier;
use Symfony\Component\Security\Http\Authenticator\OidcLoginAuthenticator;
use Symfony\Component\Security\Http\Authenticator\Passport\Badge\UserBadge;
use Symfony\Component\Security\Http\HttpUtils;
use Symfony\Component\Security\Http\OAuth2\ClientAuthentication\ClientSecretBasic;
use Symfony\Component\Security\Http\Oidc\OidcDiscovery;
use Symfony\Contracts\Cache\CacheInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * The authorization code flow with PKCE, for the OIDC providers of the configuration. Everything that decides
 * whether a callback is genuine — state, nonce, PKCE, issuer, audience, signature, expiry — is Symfony's own
 * `OidcLoginAuthenticator`, driven here by hand because every provider shares the one `SsoAuthenticator` of the firewall.
 * It stays in front of the session: the attempt it opens lives there until the callback consumes it.
 */
final readonly class OidcFlow
{
    // how far the clocks of Ada and of the provider may drift apart before an ID token is refused
    private const int ALLOWED_CLOCK_DRIFT = 30;
    // a re-authentication must have happened this recently (the "very recent" window of security.yaml is longer)
    private const int REAUTH_MAX_AGE = 300;

    public function __construct(
        private HttpClientInterface $publicClient,
        private HttpClientInterface $httpClient,
        private CacheInterface $cache,
        private ClockInterface $clock,
        private AppUrl $appUrl,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * @throws SsoException
     */
    public function start(OidcSettings $settings, Request $request, bool $reauth): RedirectResponse
    {
        try {
            $response = $this->authenticator($settings, $reauth)->start($request);
        } catch (\Throwable $e) {
            $this->logger->warning('The OIDC authorization request could not be started.', ['provider' => $settings->providerId, 'exception' => $e]);

            throw new SsoException(SsoException::FAILED, 'The OIDC authorization request could not be started.', $e);
        }

        return $response instanceof RedirectResponse ? $response : throw new SsoException(SsoException::FAILED, 'The OIDC authenticator did not redirect.');
    }

    /**
     * @throws SsoException
     */
    public function authenticate(OidcSettings $settings, Request $request, bool $reauth): SsoIdentity
    {
        try {
            $passport = $this->authenticator($settings, $reauth)->authenticate($request);
            $claims = $passport->getBadge(UserBadge::class)?->getAttributes() ?? [];
            $authTime = $passport->getAttribute('oidc_auth_time');
            $methods = $passport->getAttribute('oidc_amr');
        } catch (AuthenticationException $e) {
            $code = $this->codeOf($e, $request);
            if (SsoException::FAILED === $code) {
                // the reason is Symfony's own wording, or what the provider answered once the state proved the
                // callback is its own: without it an operator only ever reads "sso_failed"
                $this->logger->warning('An OIDC sign-in failed.', ['provider' => $settings->providerId, 'reason' => mb_substr((string) preg_replace('/[\x00-\x1f\x7f]+/', ' ', $e->getMessage()), 0, 300)]);
            }

            throw new SsoException($code, $e->getMessage(), $e);
        } catch (\Throwable $e) {
            $this->logger->warning('The OIDC provider could not be reached or answered something unusable.', ['provider' => $settings->providerId, 'exception' => $e]);

            throw new SsoException(SsoException::FAILED, 'The OIDC provider could not be reached.', $e);
        }

        $subject = $claims['sub'] ?? null;
        if (!\is_string($subject) || '' === $subject) {
            throw new SsoException(SsoException::FAILED, 'The OIDC answer carries no subject.');
        }

        [$first, $last] = $this->names($claims);

        return new SsoIdentity(
            $settings->providerId,
            $subject,
            \is_string($claims['email'] ?? null) ? $claims['email'] : null,
            true === ($claims['email_verified'] ?? null) || 'true' === ($claims['email_verified'] ?? null),
            $first,
            $last,
            \is_int($authTime) ? $authTime : null,
            \is_array($methods) ? array_values(array_filter($methods, \is_string(...))) : [],
            $settings->issuer,
        );
    }

    public function callbackUrl(string $providerId): string
    {
        return $this->appUrl->absolute('/api/web/login/sso/'.$providerId.'/callback');
    }

    private function authenticator(OidcSettings $settings, bool $reauth): OidcLoginAuthenticator
    {
        $client = ($settings->allowPrivateNetwork ? $this->httpClient : $this->publicClient)->withOptions(['timeout' => 10]);
        $discovery = new OidcDiscovery(
            $client,
            $this->cache,
            issuer: $settings->issuer,
            cacheKey: 'sso_oidc_discovery.'.hash('sha256', $settings->issuer),
            checkedEndpoints: ['authorization_endpoint', 'token_endpoint', 'userinfo_endpoint', 'jwks_uri'],
        );

        return new OidcLoginAuthenticator(
            new HttpUtils(),
            new InMemoryUserProvider(),
            new OidcClient($client, $discovery, $settings->clientId, new ClientSecretBasic($settings->clientSecret)),
            $discovery,
            new OidcIdToken($this->clock, self::ALLOWED_CLOCK_DRIFT),
            $settings->clientId,
            self::unused(),
            self::unused(),
            [
                // an absolute URL: it goes through HttpUtils::generateUri untouched, and it is the very value
                // the provider has registered
                'check_path' => $this->callbackUrl($settings->providerId),
                'scope' => $settings->scopes,
                'user_data_source' => 'userinfo',
            ] + ($reauth ? ['max_age' => self::REAUTH_MAX_AGE] : []),
            $reauth ? ['prompt' => 'login'] : [],
            new OidcSignatureVerifier($discovery, $this->cache, $client, $settings->idTokenAlgorithms, clock: $this->clock),
            $this->clock,
        );
    }

    private function codeOf(AuthenticationException $e, Request $request): string
    {
        if ('access_denied' === $request->query->getString('error')) {
            return SsoException::DENIED;
        }

        return str_starts_with($e->getMessage(), 'Invalid OIDC state') ? SsoException::INVALID_STATE : SsoException::FAILED;
    }

    /**
     * @param array<string, mixed> $claims
     *
     * @return array{0: ?string, 1: ?string}
     */
    private function names(array $claims): array
    {
        $first = \is_string($claims['given_name'] ?? null) ? trim($claims['given_name']) : '';
        $last = \is_string($claims['family_name'] ?? null) ? trim($claims['family_name']) : '';
        if ('' === $first && '' === $last) {
            // no split name: "name" is cut at its first space, a bare username goes in the first name
            $full = trim(\is_string($claims['name'] ?? null) ? $claims['name'] : '');
            if ('' === $full) {
                $full = trim(\is_string($claims['preferred_username'] ?? null) ? $claims['preferred_username'] : '');
            }
            $parts = explode(' ', $full, 2);
            $first = $parts[0];
            $last = trim($parts[1] ?? '');
        }

        return ['' === $first ? null : $first, '' === $last ? null : $last];
    }

    // the authenticator's handlers answer a request the firewall runs, which this never is: Ada's own
    // SsoAuthenticator turns the outcome into a response
    private static function unused(): AuthenticationSuccessHandlerInterface&AuthenticationFailureHandlerInterface
    {
        return new class implements AuthenticationSuccessHandlerInterface, AuthenticationFailureHandlerInterface {
            public function onAuthenticationSuccess(Request $request, TokenInterface $token): Response
            {
                throw new \LogicException('Not meant to be called.');
            }

            public function onAuthenticationFailure(Request $request, AuthenticationException $exception): Response
            {
                throw new \LogicException('Not meant to be called.');
            }
        };
    }
}

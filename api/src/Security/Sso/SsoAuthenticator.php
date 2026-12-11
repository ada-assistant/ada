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

use App\Entity\User;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Security\Core\Authentication\AuthenticationMethod;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Exception\AccountStatusException;
use Symfony\Component\Security\Core\Exception\AuthenticationException;
use Symfony\Component\Security\Http\Authenticator\AbstractAuthenticator;
use Symfony\Component\Security\Http\Authenticator\InteractiveAuthenticatorInterface;
use Symfony\Component\Security\Http\Authenticator\Passport\Badge\RememberMeBadge;
use Symfony\Component\Security\Http\Authenticator\Passport\Badge\UserBadge;
use Symfony\Component\Security\Http\Authenticator\Passport\Passport;
use Symfony\Component\Security\Http\Authenticator\Passport\SelfValidatingPassport;
use Symfony\Component\Security\Http\Authenticator\Token\PostAuthenticationToken;

/**
 * The one authenticator of every SSO provider. Providers do not add an authenticator to the firewall: this one
 * answers the callback of any of them (`/api/web/login/sso/{provider}/callback`) and hands the request to the
 * provider the path names. It always ends in a redirect: it is a browser navigation, a JSON error would be
 * unreadable there.
 */
final class SsoAuthenticator extends AbstractAuthenticator implements InteractiveAuthenticatorInterface
{
    private const string CALLBACK = '#^/api/web/login/sso/([a-z0-9][a-z0-9-]*)/callback$#';
    private const string INTENT = '_sso_intent';
    // the proof of a sign-in nobody can date: never recent, and it leaves the proofs the session already holds alone
    private const string UNDATED = 'sso_undated';

    public function __construct(
        private readonly SsoProviderRegistry $providers,
        private readonly SsoAccountResolver $resolver,
        private readonly TokenStorageInterface $tokenStorage,
        private readonly LoggerInterface $logger,
    ) {
    }

    public function supports(Request $request): bool
    {
        return $request->isMethod('GET') && 1 === preg_match(self::CALLBACK, $request->getPathInfo());
    }

    public function authenticate(Request $request): Passport
    {
        preg_match(self::CALLBACK, $request->getPathInfo(), $match);
        $providerId = $match[1];

        // read first and burned whatever happens: a callback is played once
        $intent = SsoLoginIntent::pull($request->getSession());
        $request->attributes->set(self::INTENT, $intent);

        $provider = $this->providers->get($providerId);
        if (null === $provider) {
            throw new SsoException(SsoException::FAILED, 'The callback names a provider that is not set up.');
        }
        // the attempt was opened for this provider: an answer to another one is not its answer
        if (null === $intent || $intent->provider !== $providerId) {
            throw new SsoException(SsoException::INVALID_STATE, 'No sign-in was started for this provider.');
        }

        $current = $this->tokenStorage->getToken()?->getUser();
        $current = $current instanceof User ? $current : null;

        try {
            $identity = $provider->authenticate($request, $intent->reauth);
            if (null !== $intent->linkUserId) {
                // attaching is asked by a signed-in account, and answered in the same session
                if ($current?->getId() !== $intent->linkUserId) {
                    throw new SsoException(SsoException::INVALID_STATE, 'The account that asked to attach the identity is not the one signed in.');
                }
                $this->resolver->attach($current, $identity);
                $user = $current;
            } else {
                // a re-authentication proves the person already signed in is still there: another account
                // answering it would silently swap the session
                $user = $this->resolver->resolve($identity, $provider->accountPolicy(), $intent->reauth ? $current : null);
            }
        } catch (SsoException $e) {
            throw $e;
        } catch (\Throwable $e) {
            // a provider that breaks its contract is a fault, not a refusal
            $this->logger->error('An SSO provider failed while answering a callback.', ['provider' => $providerId, 'exception' => $e]);

            throw new SsoException(SsoException::FAILED, 'The SSO provider failed.', $e);
        }

        $passport = new SelfValidatingPassport(new UserBadge($user->getUserIdentifier(), static fn (): User => $user));
        if ($intent->remember) {
            $passport->addBadge((new RememberMeBadge())->enable());
        }
        $passport->setAttribute('sso_identity', $identity);
        $passport->setAttribute('sso_reauth', $intent->reauth);

        return $passport;
    }

    public function createToken(Passport $passport, string $firewallName): TokenInterface
    {
        $user = $passport->getUser();
        $token = new PostAuthenticationToken($user, $firewallName, $user->getRoles());

        // "auth_time" is when the person typed their credentials at the provider, which a silent SSO login can
        // place hours ago: the proof of a recent sign-in dates from then, never from the future
        $identity = $passport->getAttribute('sso_identity');
        if (!$identity instanceof SsoIdentity) {
            return $token;
        }

        $methods = [] !== $identity->methods ? $identity->methods : [AuthenticationMethod::UNSPECIFIED];
        if (null !== $identity->authTime) {
            $token->setAuthenticationProofs(array_fill_keys($methods, min($identity->authTime, time())));
        } elseif (true === $passport->getAttribute('sso_reauth')) {
            // a provider that accepts a re-authentication vouches for a sign-in that just happened
            $token->setAuthenticationProofs(array_fill_keys($methods, time()));
        } else {
            // a token left without any proof would be given one dated now, for a sign-in that may be weeks old
            $token->setAuthenticationProofs([self::UNDATED => 0]);
        }

        return $token;
    }

    public function onAuthenticationSuccess(Request $request, TokenInterface $token, string $firewallName): Response
    {
        $intent = $request->attributes->get(self::INTENT);
        $user = $token->getUser();
        $this->logger->info('A user signed in through SSO.', ['provider' => $intent instanceof SsoLoginIntent ? $intent->provider : null, 'owner_id' => $user instanceof User ? $user->getId() : null]);

        return new RedirectResponse($intent instanceof SsoLoginIntent ? $intent->redirect ?? '/' : '/');
    }

    public function onAuthenticationFailure(Request $request, AuthenticationException $exception): Response
    {
        $code = match (true) {
            $exception instanceof SsoException => $exception->errorCode(),
            // the user checker's refusal of a blocked account
            $exception instanceof AccountStatusException => SsoException::BLOCKED,
            default => SsoException::FAILED,
        };
        $intent = $request->attributes->get(self::INTENT);
        // the message may quote what the provider sent: it is not logged, the code says enough
        $this->logger->info('An SSO sign-in was refused.', ['code' => $code, 'exception_class' => $exception::class]);

        return new RedirectResponse(SsoLoginIntent::failureUrl($code, $intent instanceof SsoLoginIntent ? $intent : null));
    }

    public function isInteractive(): bool
    {
        return true;
    }
}

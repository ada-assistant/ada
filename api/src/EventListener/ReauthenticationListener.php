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

namespace App\EventListener;

use App\Entity\User;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Exception\BadCredentialsException;
use Symfony\Component\Security\Http\Authenticator\Passport\Badge\RememberMeBadge;
use Symfony\Component\Security\Http\Event\CheckPassportEvent;
use Symfony\Component\Security\Http\Event\LoginFailureEvent;
use Symfony\Component\Security\Http\Event\LoginSuccessEvent;
use Symfony\Component\Security\Http\RememberMe\ResponseListener;

/**
 * The SPA confirms an identity in a dialog by logging in again through the usual authenticators, with
 * `X-Ada-Reauth: 1`. The header only restricts: the account must be the signed-in one, and the
 * session's remember-me series survives the attempt.
 */
final readonly class ReauthenticationListener
{
    public const string HEADER = 'X-Ada-Reauth';
    private const string REMEMBER_ME_COOKIE = 'REMEMBERME';
    private const string HIDDEN_COOKIE_ATTRIBUTE = '_reauth_hidden_remember_me';

    public function __construct(
        private TokenStorageInterface $tokenStorage,
        private RequestStack $requestStack,
    ) {
    }

    public static function isReauthentication(LoginSuccessEvent $event): bool
    {
        $previous = $event->getPreviousToken()?->getUser();
        $user = $event->getUser();

        // asking for a re-authentication is open to anyone: only a session of the same account makes it one
        if (!$previous instanceof User || !$user instanceof User || $previous->getId() !== $user->getId()) {
            return false;
        }

        return true === $event->getPassport()->getAttribute('sso_reauth') || '1' === $event->getRequest()->headers->get(self::HEADER);
    }

    #[AsEventListener(dispatcher: 'security.event_dispatcher.main')]
    public function onCheckPassport(CheckPassportEvent $event): void
    {
        $current = $this->tokenStorage->getToken()?->getUser();
        $request = $this->requestStack->getMainRequest();
        if (!$current instanceof User || null === $request || !self::isReauth($request)) {
            return;
        }

        $user = $event->getPassport()->getUser();
        if (!$user instanceof User || $user->getId() !== $current->getId()) {
            throw new BadCredentialsException();
        }
    }

    // between CheckRememberMeConditionsListener (-32) and RememberMeListener (-64): that one clears the
    // browser's series whenever the passport carries the badge, so a session that has one gets a fresh one
    #[AsEventListener(dispatcher: 'security.event_dispatcher.main', priority: -48)]
    public function onLoginSuccess(LoginSuccessEvent $event): void
    {
        $request = $event->getRequest();
        if (!self::isReauth($request) || !$request->cookies->has(self::REMEMBER_ME_COOKIE)) {
            return;
        }

        $passport = $event->getPassport();
        if ($passport->hasBadge(RememberMeBadge::class)) {
            $passport->getBadge(RememberMeBadge::class)->enable();
        }
    }

    // a typo in the dialog must not sign the browser's remember-me series out. RememberMeListener
    // (priority 0) deletes the series named by the request's cookie and sets a clearing cookie: hide
    // the cookie from it, then take the clearing cookie back
    #[AsEventListener(dispatcher: 'security.event_dispatcher.main', priority: 16)]
    public function hideRememberMeCookie(LoginFailureEvent $event): void
    {
        $request = $event->getRequest();
        if (!$this->isSignedInReauth($request) || !\is_string($cookie = $request->cookies->get(self::REMEMBER_ME_COOKIE))) {
            return;
        }

        $request->attributes->set(self::HIDDEN_COOKIE_ATTRIBUTE, $cookie);
        $request->cookies->remove(self::REMEMBER_ME_COOKIE);
    }

    #[AsEventListener(dispatcher: 'security.event_dispatcher.main', priority: -16)]
    public function restoreRememberMeCookie(LoginFailureEvent $event): void
    {
        $request = $event->getRequest();
        if (!\is_string($cookie = $request->attributes->get(self::HIDDEN_COOKIE_ATTRIBUTE))) {
            return;
        }

        $request->cookies->set(self::REMEMBER_ME_COOKIE, $cookie);
        $request->attributes->remove(self::HIDDEN_COOKIE_ATTRIBUTE);
        $request->attributes->remove(ResponseListener::COOKIE_ATTR_NAME);
        $request->attributes->remove(ResponseListener::COOKIES_ATTR_NAME);
    }

    private function isSignedInReauth(Request $request): bool
    {
        return self::isReauth($request) && $this->tokenStorage->getToken()?->getUser() instanceof User;
    }

    private static function isReauth(Request $request): bool
    {
        return '1' === $request->headers->get(self::HEADER);
    }
}

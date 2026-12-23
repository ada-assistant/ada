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
use App\Security\BrowserRecognition;
use App\Security\BrowserVisit;
use App\Security\SecurityAlerts;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\Security\Core\Authentication\Token\RememberMeToken;
use Symfony\Component\Security\Http\Event\LoginSuccessEvent;

/**
 * Warns the owner of a sign-in from a browser the account has never used, and sets the cookie that
 * makes it known from then on.
 */
final readonly class BrowserAlertListener
{
    public const string NEW_BROWSER_ATTRIBUTE = '_ada_new_browser';
    private const int COOKIE_LIFETIME = 400 * 86400;

    public function __construct(
        private BrowserRecognition $recognition,
        private SecurityAlerts $alerts,
        // a script signing in without its cookie must not fill an inbox
        #[Autowire(service: 'limiter.security_alert_browser')]
        private RateLimiterFactory $limiter,
    ) {
    }

    // after TotpChallengeListener (128), which stops the event of a password that still owes a code, and
    // before the audit and the session listeners (-128), which read the outcome
    #[AsEventListener(dispatcher: 'security.event_dispatcher.main', priority: -120)]
    public function onLogin(LoginSuccessEvent $event): void
    {
        $user = $event->getUser();
        // a remember-me cookie coming back is not a sign-in, nor is confirming one's identity
        if (!$user instanceof User || $event->getAuthenticatedToken() instanceof RememberMeToken || ReauthenticationListener::isReauthentication($event)) {
            return;
        }

        $request = $event->getRequest();
        if (BrowserVisit::Unknown !== $this->recognition->recognize($request, $user)) {
            return;
        }

        $request->attributes->set(self::NEW_BROWSER_ATTRIBUTE, true);
        if ($this->limiter->create((string) $user->getId())->consume()->isAccepted()) {
            $this->alerts->newBrowser($user);
        } else {
            $this->recognition->unlearn($request, $user);
        }
    }

    #[AsEventListener(event: KernelEvents::RESPONSE)]
    public function onResponse(ResponseEvent $event): void
    {
        $request = $event->getRequest();
        $token = $request->attributes->get(BrowserRecognition::PENDING_ATTRIBUTE);
        if (!$event->isMainRequest() || !\is_string($token)) {
            return;
        }

        $event->getResponse()->headers->setCookie(Cookie::create(BrowserRecognition::COOKIE, $token, time() + self::COOKIE_LIFETIME, '/api/web', null, null, true, false, Cookie::SAMESITE_LAX));
    }
}

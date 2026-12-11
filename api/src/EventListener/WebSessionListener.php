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
use App\Enum\WebSessionMethod;
use App\Security\Sso\SsoAuthenticator;
use App\Security\WebEntryPoint;
use App\Security\WebSessionRegistry;
use Symfony\Bundle\SecurityBundle\Debug\TraceableFirewallListener;
use Symfony\Bundle\SecurityBundle\EventListener\FirewallListener;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Mercure\Authorization;
use Symfony\Component\Security\Core\Authentication\Token\RememberMeToken;
use Symfony\Component\Security\Core\Authorization\Voter\AuthenticatedVoter;
use Symfony\Component\Security\Http\AccessMapInterface;
use Symfony\Component\Security\Http\Authenticator\Debug\TraceableAuthenticator;
use Symfony\Component\Security\Http\Event\LoginSuccessEvent;
use Symfony\Component\Security\Http\Event\LogoutEvent;
use Symfony\Component\Security\Http\Event\TokenDeauthenticatedEvent;
use Webauthn\Bundle\Security\Http\Authenticator\WebauthnAuthenticator;

/**
 * Keeps one WebSession row per signed-in browser, and signs out a browser whose row was closed
 * from another one.
 */
final readonly class WebSessionListener
{
    public function __construct(
        private WebSessionRegistry $registry,
        private Security $security,
        #[Autowire(service: 'security.access_map')]
        private AccessMapInterface $accessMap,
        private WebEntryPoint $entryPoint,
        private Authorization $mercureAuthorization,
    ) {
    }

    // after the remember-me listener (-64), so the cookie this login sets is known
    #[AsEventListener(dispatcher: 'security.event_dispatcher.main', priority: -128)]
    public function onLogin(LoginSuccessEvent $event): void
    {
        $user = $event->getUser();
        if (!$user instanceof User) {
            return;
        }

        $authenticator = $event->getAuthenticator();
        if ($authenticator instanceof TraceableAuthenticator) {
            $authenticator = $authenticator->getAuthenticator();
        }

        $this->registry->open($event->getRequest(), $user, match (true) {
            $event->getAuthenticatedToken() instanceof RememberMeToken => WebSessionMethod::REMEMBER_ME,
            $authenticator instanceof WebauthnAuthenticator => WebSessionMethod::PASSKEY,
            $authenticator instanceof SsoAuthenticator => WebSessionMethod::SSO,
            default => WebSessionMethod::PASSWORD,
        });
    }

    #[AsEventListener(event: KernelEvents::REQUEST, after: [FirewallListener::class.'::onKernelRequest', TraceableFirewallListener::class.'::onKernelRequest'])]
    public function onRequest(RequestEvent $event): void
    {
        $request = $event->getRequest();
        if (!$event->isMainRequest() || !$request->hasPreviousSession() || 'main' !== $this->security->getFirewallConfig($request)?->getName()) {
            return;
        }

        $token = $this->security->getToken();
        $user = $token?->getUser();
        if (!$user instanceof User) {
            return;
        }

        $session = $this->registry->current($request);
        if (null !== $session && $session->getOwner() === $user) {
            $this->registry->touch($session);

            return;
        }

        // a session whose user never went through a login event (a test's loginUser()) gets its row
        // now, so that every authenticated session can be listed and closed
        if (null !== $session || !$this->registry->isTracked($request)) {
            $this->registry->open($request, $user, $token instanceof RememberMeToken ? WebSessionMethod::REMEMBER_ME : WebSessionMethod::PASSWORD);

            return;
        }

        // onLogout() below also takes the Mercure subscriber cookie away
        $this->security->logout(false);

        // the firewall already let this request through as the user it no longer is
        [$attributes] = $this->accessMap->getPatterns($request);
        if ([AuthenticatedVoter::PUBLIC_ACCESS] !== $attributes) {
            $event->setResponse($this->entryPoint->start($request));
        }
    }

    #[AsEventListener(dispatcher: 'security.event_dispatcher.main')]
    public function onLogout(LogoutEvent $event): void
    {
        $this->forget($event->getRequest());
    }

    // the firewall dropped the token on its own: the account was blocked while this session was open
    #[AsEventListener]
    public function onDeauthenticated(TokenDeauthenticatedEvent $event): void
    {
        $this->forget($event->getRequest());
    }

    private function forget(Request $request): void
    {
        if (null !== $session = $this->registry->current($request)) {
            $this->registry->close($session);
        }
        // the subscriber token would otherwise keep this browser on the user's topics until it expires
        $this->mercureAuthorization->clearCookie($request);
    }
}

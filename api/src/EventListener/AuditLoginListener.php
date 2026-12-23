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

use App\Audit\AuditLogger;
use App\Entity\User;
use App\Enum\AuditAction;
use App\Http\RequestOrigin;
use App\Http\RequestPath;
use App\Repository\UserRepository;
use App\Security\Sso\SsoAuthenticator;
use App\Security\Sso\SsoException;
use App\Security\Sso\SsoIdentity;
use App\Security\Totp\TotpLoginAuthenticator;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\Security\Core\Authentication\Token\RememberMeToken;
use Symfony\Component\Security\Core\Exception\AccountStatusException;
use Symfony\Component\Security\Core\Exception\AuthenticationException;
use Symfony\Component\Security\Core\Exception\TooManyLoginAttemptsAuthenticationException;
use Symfony\Component\Security\Http\Authenticator\AuthenticatorInterface;
use Symfony\Component\Security\Http\Authenticator\Debug\TraceableAuthenticator;
use Symfony\Component\Security\Http\Authenticator\JsonLoginAuthenticator;
use Symfony\Component\Security\Http\Authenticator\Passport\Badge\UserBadge;
use Symfony\Component\Security\Http\Event\LoginFailureEvent;
use Symfony\Component\Security\Http\Event\LoginSuccessEvent;
use Symfony\Component\Security\Http\Event\LogoutEvent;
use Webauthn\Bundle\Security\Http\Authenticator\WebauthnAuthenticator;

/**
 * Sign-ins of the web firewall only: the `api` one authenticates every request of a terminal.
 */
final readonly class AuditLoginListener
{
    private const string LOGOUT_PATH = '/api/web/logout';

    public function __construct(
        private AuditLogger $audit,
        private UserRepository $users,
        // anyone can fail a sign-in: what one address may write is bounded
        #[Autowire(service: 'limiter.audit_login_failure')]
        private RateLimiterFactory $failures,
    ) {
    }

    // after TotpChallengeListener (128), which stops the event of a password that still owes a code
    #[AsEventListener(dispatcher: 'security.event_dispatcher.main', priority: -128)]
    public function onSuccess(LoginSuccessEvent $event): void
    {
        $user = $event->getUser();
        // a remember-me cookie coming back is not a sign-in
        if (!$user instanceof User || $event->getAuthenticatedToken() instanceof RememberMeToken) {
            return;
        }

        $passport = $event->getPassport();
        $identity = $passport->getAttribute('sso_identity');
        $reauth = ReauthenticationListener::isReauthentication($event);

        $this->audit->record($reauth ? AuditAction::LOGIN_REAUTHENTICATED : AuditAction::LOGIN_SUCCEEDED, $user, context: [
            'method' => self::method($event->getAuthenticator()),
            'provider' => $identity instanceof SsoIdentity ? $identity->provider : null,
            'new_browser' => true === $event->getRequest()->attributes->get(BrowserAlertListener::NEW_BROWSER_ATTRIBUTE) ?: null,
        ]);
    }

    #[AsEventListener(dispatcher: 'security.event_dispatcher.main')]
    public function onFailure(LoginFailureEvent $event): void
    {
        $request = $event->getRequest();
        $target = $this->target($event);
        // by network rather than by address, which an IPv6 host changes at will; and an account has its own
        // budget, or thirty identifiers of nobody would hide the attempts on a real one that follow
        $bucket = RequestOrigin::anonymizedIp($request).(null === $target ? '' : '|'.$target->getId());
        if (!$this->failures->create($bucket)->consume()->isAccepted()) {
            return;
        }

        $method = self::method($event->getAuthenticator());

        $this->audit->record(AuditAction::LOGIN_FAILED, subject: $target, context: [
            'method' => $method,
            'provider' => 'sso' === $method ? self::provider($request) : null,
            'reason' => self::reason($event->getException(), $method),
        ], success: false);
    }

    #[AsEventListener(dispatcher: 'security.event_dispatcher.main')]
    public function onLogout(LogoutEvent $event): void
    {
        $user = $event->getToken()?->getUser();
        // the firewall also signs out a browser whose session was closed, and a deleted account
        if ($user instanceof User && RequestPath::isUnder($event->getRequest(), self::LOGOUT_PATH)) {
            $this->audit->record(AuditAction::LOGOUT, $user);
        }
    }

    // the account a refused sign-in aimed at: an identifier that matches none is never kept,
    // it is often a password typed in the wrong field
    private function target(LoginFailureEvent $event): ?User
    {
        $passport = $event->getPassport();
        if (null === $passport || !$passport->hasBadge(UserBadge::class)) {
            return null;
        }

        $badge = $passport->getBadge(UserBadge::class);
        try {
            $user = $badge->getUser();
        } catch (\Throwable) {
            // refused before the user provider was set (throttling), or nobody of that name
            $user = $this->users->findOneByEmail($badge->getUserIdentifier());
        }

        return $user instanceof User ? $user : null;
    }

    private static function method(AuthenticatorInterface $authenticator): ?string
    {
        if ($authenticator instanceof TraceableAuthenticator) {
            $authenticator = $authenticator->getAuthenticator();
        }

        return match (true) {
            $authenticator instanceof JsonLoginAuthenticator => 'password',
            $authenticator instanceof WebauthnAuthenticator => 'passkey',
            $authenticator instanceof SsoAuthenticator => 'sso',
            $authenticator instanceof TotpLoginAuthenticator => 'totp',
            default => null,
        };
    }

    private static function provider(Request $request): ?string
    {
        $provider = $request->attributes->get('provider');

        return \is_string($provider) ? $provider : null;
    }

    // a closed list: the message of an exception may quote what was typed
    private static function reason(AuthenticationException $exception, ?string $method): string
    {
        for ($cause = $exception; null !== $cause; $cause = $cause->getPrevious()) {
            if ($cause instanceof SsoException) {
                return $cause->errorCode();
            }
            if ($cause instanceof TooManyLoginAttemptsAuthenticationException) {
                return 'throttled';
            }
            if ($cause instanceof AccountStatusException) {
                return 'blocked';
            }
        }

        if ('totp' !== $method) {
            return 'bad_credentials';
        }

        return match ($exception->getMessageKey()) {
            'login.totp.too_many_attempts' => 'throttled',
            'login.totp.expired' => 'expired',
            default => 'bad_code',
        };
    }
}

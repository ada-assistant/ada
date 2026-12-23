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

namespace App\Security\Totp;

use App\Audit\AuditLogger;
use App\Entity\User;
use App\Enum\AuditAction;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Http\Authenticator\Debug\TraceableAuthenticator;
use Symfony\Component\Security\Http\Authenticator\JsonLoginAuthenticator;
use Symfony\Component\Security\Http\Event\LoginSuccessEvent;

/**
 * A correct password is not a login for a user with an authenticator app: the token the firewall
 * just set is withdrawn and the SPA is told to ask for a code (a LoginResultResource). A passkey is a strong factor on its
 * own and a remember-me cookie was issued after a full login: neither comes through here.
 *
 * Stopping the event is what keeps the rest of a login from happening (remember-me cookie,
 * WebSession row, login throttling reset), hence the priority above all of them.
 */
#[AsEventListener(dispatcher: 'security.event_dispatcher.main', priority: 128)]
final readonly class TotpChallengeListener
{
    public function __construct(
        private TotpManager $totp,
        private TotpChallenge $challenge,
        private TokenStorageInterface $tokenStorage,
        private AuditLogger $audit,
    ) {
    }

    public function __invoke(LoginSuccessEvent $event): void
    {
        $authenticator = $event->getAuthenticator();
        if ($authenticator instanceof TraceableAuthenticator) {
            $authenticator = $authenticator->getAuthenticator();
        }

        $user = $event->getUser();
        if (!$authenticator instanceof JsonLoginAuthenticator || !$user instanceof User || !$this->totp->isEnabled($user)) {
            return;
        }

        // abandoning the code of a re-authentication must leave the session as it was (stale, but there)
        $previous = $event->getPreviousToken();
        $reauthentication = $previous?->getUser() instanceof User && $previous->getUser()->getId() === $user->getId();
        $this->tokenStorage->setToken($reauthentication ? $previous : null);
        $this->challenge->start($event->getRequest(), $user);
        // the listeners that write a sign-in never run: without this line, a password somebody else knows and
        // an app that stopped them would leave the owner nothing to read
        if (!$reauthentication) {
            $this->audit->record(AuditAction::LOGIN_CHALLENGED, $user, context: ['method' => 'password']);
        }
        $event->setResponse(new JsonResponse(['user' => null, 'two_factor' => true]));
        $event->stopPropagation();
    }
}

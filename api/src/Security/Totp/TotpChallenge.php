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

use App\Entity\User;
use App\Repository\UserRepository;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\HttpFoundation\Request;

/**
 * What the session holds between a correct password and the code of the authenticator app: who
 * is signing in, until when, and how many codes were tried. No security token exists meanwhile.
 */
final readonly class TotpChallenge
{
    private const string SESSION_KEY = '_totp_challenge';
    private const int LIFETIME_SECONDS = 300;
    private const int MAX_ATTEMPTS = 5;

    public function __construct(
        private UserRepository $users,
        private ClockInterface $clock,
    ) {
    }

    public function start(Request $request, User $user): void
    {
        $session = $request->getSession();
        // the password step changed what this session may do: a session id known before it is dropped
        $session->migrate(true);
        $session->set(self::SESSION_KEY, [
            'user' => $user->getId(),
            'expires' => $this->clock->now()->getTimestamp() + self::LIFETIME_SECONDS,
            'attempts' => 0,
        ]);
    }

    /**
     * The user who passed the password step, counting this attempt; null when there is no
     * challenge left to answer (none, expired, or too many codes tried).
     */
    public function attempt(Request $request): ?User
    {
        if (!$request->hasPreviousSession()) {
            return null;
        }

        $session = $request->getSession();
        $challenge = $session->get(self::SESSION_KEY);
        if (!\is_array($challenge) || !\is_int($challenge['user'] ?? null) || !\is_int($challenge['expires'] ?? null) || !\is_int($challenge['attempts'] ?? null)) {
            return null;
        }
        if ($challenge['expires'] < $this->clock->now()->getTimestamp() || $challenge['attempts'] >= self::MAX_ATTEMPTS) {
            $session->remove(self::SESSION_KEY);

            return null;
        }

        ++$challenge['attempts'];
        $session->set(self::SESSION_KEY, $challenge);

        return $this->users->find($challenge['user']);
    }

    public function clear(Request $request): void
    {
        if ($request->hasSession()) {
            $request->getSession()->remove(self::SESSION_KEY);
        }
    }
}

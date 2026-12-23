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

namespace App\Security;

use App\Entity\User;
use App\Repository\KnownBrowserRepository;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\HttpFoundation\Request;

/**
 * Tells a browser an account has used from one it has not, by a cookie: a User-Agent and an address
 * change with every update and every network, and are copied for free. The cookie proves nothing, it
 * only spares the owner an alert. The cookie is set on the response by BrowserAlertListener.
 */
final readonly class BrowserRecognition
{
    public const string COOKIE = 'ada_browser';
    public const string PENDING_ATTRIBUTE = '_ada_browser_token';
    private const int MAX_USER_AGENT = 255;

    public function __construct(
        private KnownBrowserRepository $browsers,
        private ClockInterface $clock,
    ) {
    }

    public function recognize(Request $request, User $user): BrowserVisit
    {
        $now = $this->clock->now();
        $agent = self::userAgent($request);
        $token = self::tokenOf($request);
        if (null !== $token && $this->browsers->touch($user, hash('sha256', $token), $now, $agent)) {
            $request->attributes->set(self::PENDING_ATTRIBUTE, $token);

            return BrowserVisit::Known;
        }

        $this->learn($request, $user, $token, $now);

        return $this->browsers->claimFirstSignIn($user, $now) ? BrowserVisit::First : BrowserVisit::Unknown;
    }

    // whoever holds the link of a reset is the owner as far as a password can tell: their browser is the known one
    public function remember(Request $request, User $user): void
    {
        $this->learn($request, $user, self::tokenOf($request), $this->clock->now());
    }

    // the browser `recognize()` just learnt is one nobody was told about: it stays new for its next sign-in
    public function unlearn(Request $request, User $user): void
    {
        $token = $request->attributes->get(self::PENDING_ATTRIBUTE);
        if (\is_string($token)) {
            $this->browsers->remove($user, hash('sha256', $token));
        }
    }

    // a browser shared by two accounts keeps one token; a value this instance never handed out is somebody's
    // choice, and whoever chose it could present it again
    private function learn(Request $request, User $user, ?string $token, \DateTimeImmutable $now): void
    {
        if (null === $token || !$this->browsers->isIssued(hash('sha256', $token))) {
            $token = bin2hex(random_bytes(32));
        }

        $request->attributes->set(self::PENDING_ATTRIBUTE, $token);
        $this->browsers->add($user, hash('sha256', $token), $now, self::userAgent($request));
    }

    // `$keep`: the browser of this request stays known
    public function forget(User $user, ?Request $keep = null): void
    {
        $token = null === $keep ? null : self::tokenOf($keep);
        $this->browsers->forget($user, null === $token ? null : hash('sha256', $token));
    }

    private static function tokenOf(Request $request): ?string
    {
        $token = $request->cookies->get(self::COOKIE);

        return \is_string($token) && 1 === preg_match('/^[0-9a-f]{64}$/', $token) ? $token : null;
    }

    private static function userAgent(Request $request): ?string
    {
        $agent = $request->headers->get('User-Agent');

        return null === $agent ? null : mb_substr($agent, 0, self::MAX_USER_AGENT);
    }
}

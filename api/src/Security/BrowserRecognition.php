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
        $token = self::tokenOf($request) ?? bin2hex(random_bytes(32));
        $agent = self::userAgent($request);
        $request->attributes->set(self::PENDING_ATTRIBUTE, $token);

        $hash = hash('sha256', $token);
        if ($this->browsers->touch($user, $hash, $now, $agent)) {
            return BrowserVisit::Known;
        }

        $first = !$this->browsers->hasAny($user);
        $this->browsers->add($user, $hash, $now, $agent);

        return $first ? BrowserVisit::First : BrowserVisit::Unknown;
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

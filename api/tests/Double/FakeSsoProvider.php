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

namespace App\Tests\Double;

use App\Security\Sso\SsoAccountPolicy;
use App\Security\Sso\SsoException;
use App\Security\Sso\SsoIdentity;
use App\Security\Sso\SsoProviderInterface;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;

/**
 * A provider a test drives by hand. Its state is static because the kernel is rebooted between two requests of a
 * client; it is off until a test turns it on, so it does not show up on the login page of the others.
 */
final class FakeSsoProvider implements SsoProviderInterface
{
    public static bool $configured = false;
    public static SsoAccountPolicy $policy;
    public static ?SsoIdentity $identity = null;
    public static ?SsoException $startError = null;
    public static ?SsoException $authenticateError = null;
    /** @var list<bool> */
    public static array $reauthSeen = [];

    public static function reset(): void
    {
        self::$configured = false;
        self::$policy = new SsoAccountPolicy();
        self::$identity = null;
        self::$startError = null;
        self::$authenticateError = null;
        self::$reauthSeen = [];
    }

    public function id(): string
    {
        return 'fake';
    }

    public function label(): string
    {
        return 'Fake ID';
    }

    public function icon(): string
    {
        return 'lucide:key-round';
    }

    public function isConfigured(): bool
    {
        return self::$configured;
    }

    public function accountPolicy(): SsoAccountPolicy
    {
        return self::$policy;
    }

    public function start(Request $request, bool $reauth): RedirectResponse
    {
        self::$reauthSeen[] = $reauth;
        if (null !== self::$startError) {
            throw self::$startError;
        }

        return new RedirectResponse('https://idp.example.test/authorize?state=abc');
    }

    public function authenticate(Request $request, bool $reauth): SsoIdentity
    {
        if (null !== self::$authenticateError) {
            throw self::$authenticateError;
        }

        return self::$identity ?? throw new SsoException(SsoException::FAILED, 'No identity staged.');
    }
}

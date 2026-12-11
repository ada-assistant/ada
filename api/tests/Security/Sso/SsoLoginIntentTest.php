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

namespace App\Tests\Security\Sso;

use App\Security\Sso\SsoLoginIntent;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

final class SsoLoginIntentTest extends TestCase
{
    #[DataProvider('redirects')]
    public function testOnlyAPathOfTheSpaIsKept(mixed $value, ?string $expected): void
    {
        self::assertSame($expected, SsoLoginIntent::safeRedirect($value));
    }

    /**
     * @return iterable<string, array{mixed, ?string}>
     */
    public static function redirects(): iterable
    {
        yield 'a path' => ['/profile#security', '/profile#security'];
        yield 'a path with a query' => ['/chat?x=1', '/chat?x=1'];
        yield 'the root' => ['/', '/'];
        yield 'another site' => ['https://evil.test/', null];
        yield 'a protocol-relative url' => ['//evil.test', null];
        yield 'a backslash trick' => ['/\\evil.test', null];
        yield 'a relative path' => ['profile', null];
        yield 'a header injection' => ["/ok\r\nSet-Cookie: a=b", null];
        yield 'a control character' => ["/ok\x00", null];
        yield 'empty' => ['', null];
        yield 'not a string' => [['/x'], null];
        yield 'null' => [null, null];
    }

    public function testTheIntentIsReadOnce(): void
    {
        $session = new Session(new MockArraySessionStorage());
        (new SsoLoginIntent('authelia', '/settings', true, true))->store($session);

        $intent = SsoLoginIntent::pull($session);

        self::assertEquals(new SsoLoginIntent('authelia', '/settings', true, true), $intent);
        self::assertNull(SsoLoginIntent::pull($session));
    }

    public function testAStoredRedirectIsCheckedAgainWhenRead(): void
    {
        $session = new Session(new MockArraySessionStorage());
        $session->set('_sso.intent', ['provider' => 'authelia', 'redirect' => '//evil.test', 'remember' => 'yes', 'reauth' => 1]);

        $intent = SsoLoginIntent::pull($session);

        self::assertNull($intent?->redirect);
        self::assertFalse($intent->remember);
        self::assertFalse($intent->reauth);
    }

    public function testNothingOrGarbageInTheSessionIsNoIntent(): void
    {
        $session = new Session(new MockArraySessionStorage());
        self::assertNull(SsoLoginIntent::pull($session));

        $session->set('_sso.intent', 'garbage');
        self::assertNull(SsoLoginIntent::pull($session));
    }

    public function testTheFailureUrlKeepsWhereThePersonWasGoing(): void
    {
        self::assertSame('/login?sso_error=sso_denied', SsoLoginIntent::failureUrl('sso_denied', null));
        self::assertSame('/login?sso_error=sso_denied&redirect=%2Fprofile%23security&reauth=1', SsoLoginIntent::failureUrl('sso_denied', new SsoLoginIntent('x', '/profile#security', false, true)));
    }

    public function testAnUnknownCodeBecomesAGenericFailure(): void
    {
        self::assertSame('/login?sso_error=sso_failed', SsoLoginIntent::failureUrl('<script>', null));
    }
}

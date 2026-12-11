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

namespace App\Tests\Controller\Api\Web;

use App\Entity\WebSession;
use App\Factory\UserFactory;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\BrowserKit\Cookie;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Zenstruck\Foundry\Attribute\ResetDatabase;

#[ResetDatabase]
final class WebSessionApiTest extends WebTestCase
{
    use ClockSensitiveTrait;
    use WebApiTestTrait;

    private const string SAFARI_ON_IPHONE = 'Mozilla/5.0 (iPhone; CPU iPhone OS 26_0 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/26.0 Mobile/15E148 Safari/604.1';

    public function testALoginIsListedAsTheCurrentSession(): void
    {
        $client = self::createClient();
        UserFactory::createOne(['email' => 'user@example.com']);
        $this->login($client, server: ['HTTP_USER_AGENT' => self::SAFARI_ON_IPHONE, 'REMOTE_ADDR' => '203.0.113.57']);

        $data = $this->api($client, 'GET', '/api/web/me/sessions');

        self::assertResponseIsSuccessful();
        self::assertCount(1, $data['sessions']);
        self::assertSame('Safari', $data['sessions'][0]['browser']);
        self::assertSame('iPhone', $data['sessions'][0]['os']);
        self::assertSame('203.0.113.0', $data['sessions'][0]['ip']);
        self::assertSame('password', $data['sessions'][0]['method']);
        self::assertTrue($data['sessions'][0]['current']);
    }

    public function testASessionClosedFromAnotherBrowserIsSignedOutOnItsNextRequest(): void
    {
        $client = self::createClient();
        UserFactory::createOne(['email' => 'user@example.com']);
        $this->login($client);
        $phone = $this->leave($client);
        $this->login($client);

        $sessions = $this->api($client, 'GET', '/api/web/me/sessions')['sessions'];
        self::assertCount(2, $sessions);
        $other = array_values(array_filter($sessions, static fn (array $session) => !$session['current']))[0];
        $this->api($client, 'DELETE', '/api/web/me/sessions/'.$other['id']);
        self::assertResponseStatusCodeSame(204);

        $this->api($client, 'GET', '/api/web/me');
        self::assertResponseIsSuccessful();

        $this->resume($client, $phone);
        $data = $this->api($client, 'GET', '/api/web/me');
        self::assertResponseStatusCodeSame(401);
        self::assertSame('unauthenticated', $data['code']);
        // signed out for good, not once
        $this->api($client, 'GET', '/api/web/me');
        self::assertResponseStatusCodeSame(401);
    }

    public function testARememberMeCookieDoesNotBringAClosedSessionBack(): void
    {
        $client = self::createClient();
        UserFactory::createOne(['email' => 'user@example.com']);
        $this->login($client, remember: true);
        $phone = $this->leave($client);
        $this->login($client);

        $sessions = $this->api($client, 'GET', '/api/web/me/sessions')['sessions'];
        $other = array_values(array_filter($sessions, static fn (array $session) => !$session['current']))[0];
        $this->api($client, 'DELETE', '/api/web/me/sessions/'.$other['id']);

        $this->resume($client, $phone);
        $this->expireSessionCookie($client);
        $this->api($client, 'GET', '/api/web/me');

        self::assertResponseStatusCodeSame(401);
    }

    public function testARememberMeReturnReplacesTheSessionOfThatBrowser(): void
    {
        $client = self::createClient();
        UserFactory::createOne(['email' => 'user@example.com']);
        $this->login($client, remember: true);
        $this->expireSessionCookie($client);

        $data = $this->api($client, 'GET', '/api/web/me/sessions');

        self::assertResponseIsSuccessful();
        self::assertCount(1, $data['sessions']);
        self::assertSame('remember_me', $data['sessions'][0]['method']);
        self::assertTrue($data['sessions'][0]['current']);
    }

    public function testTheCookieABrowserReplacedCannotSignInAnyMore(): void
    {
        $client = self::createClient();
        UserFactory::createOne(['email' => 'user@example.com']);
        $this->login($client, remember: true);
        $copied = array_values($client->getCookieJar()->all());
        $this->login($client, remember: true);

        $this->resume($client, $copied);
        $this->expireSessionCookie($client);
        $this->api($client, 'GET', '/api/web/me');

        self::assertResponseStatusCodeSame(401);
    }

    public function testClosingASessionNeedsARecentLogin(): void
    {
        $client = self::createClient();
        UserFactory::createOne(['email' => 'user@example.com']);
        $this->login($client);
        $this->leave($client);
        $this->login($client);
        $sessions = $this->api($client, 'GET', '/api/web/me/sessions')['sessions'];
        $other = array_values(array_filter($sessions, static fn (array $session) => !$session['current']))[0];
        self::mockTime('+901 seconds');

        $data = $this->api($client, 'DELETE', '/api/web/me/sessions/'.$other['id']);

        self::assertResponseStatusCodeSame(403);
        self::assertSame('reauth_required', $data['code']);
    }

    public function testSigningInAgainInTheSameBrowserKeepsOneSession(): void
    {
        $client = self::createClient();
        UserFactory::createOne(['email' => 'user@example.com']);
        $this->login($client);
        $this->login($client);

        self::assertCount(1, $this->api($client, 'GET', '/api/web/me/sessions')['sessions']);
    }

    public function testClosingTheOthersKeepsThisSession(): void
    {
        $client = self::createClient();
        UserFactory::createOne(['email' => 'user@example.com']);
        $this->login($client, remember: true);
        $phone = $this->leave($client);
        $this->login($client);

        $this->api($client, 'POST', '/api/web/me/sessions/revoke-others');
        self::assertResponseStatusCodeSame(204);

        $sessions = $this->api($client, 'GET', '/api/web/me/sessions')['sessions'];
        self::assertCount(1, $sessions);
        self::assertTrue($sessions[0]['current']);

        $this->resume($client, $phone);
        $this->api($client, 'GET', '/api/web/me');
        self::assertResponseStatusCodeSame(401);
    }

    public function testClosingTheOthersNeedsARecentLogin(): void
    {
        $client = self::createClient();
        UserFactory::createOne(['email' => 'user@example.com']);
        $this->login($client);
        $phone = $this->leave($client);
        $this->login($client);
        self::mockTime('+901 seconds');

        $data = $this->api($client, 'POST', '/api/web/me/sessions/revoke-others');

        self::assertResponseStatusCodeSame(403);
        self::assertSame('reauth_required', $data['code']);
        $this->resume($client, $phone);
        $this->api($client, 'GET', '/api/web/me');
        self::assertResponseIsSuccessful();
    }

    public function testASessionOfAnotherUserCannotBeClosed(): void
    {
        $client = self::createClient();
        UserFactory::createOne(['email' => 'user@example.com']);
        UserFactory::createOne(['email' => 'other@example.com']);
        $this->login($client, 'other@example.com');
        $theirs = $this->api($client, 'GET', '/api/web/me/sessions')['sessions'][0]['id'];
        $other = $this->leave($client);
        $this->login($client);

        $this->api($client, 'DELETE', '/api/web/me/sessions/'.$theirs);
        self::assertResponseStatusCodeSame(403);

        $this->resume($client, $other);
        $this->api($client, 'GET', '/api/web/me');
        self::assertResponseIsSuccessful();
    }

    public function testLoggingOutRemovesTheSession(): void
    {
        $client = self::createClient();
        UserFactory::createOne(['email' => 'user@example.com']);
        $this->login($client);

        $this->api($client, 'POST', '/api/web/logout');

        self::assertResponseStatusCodeSame(204);
        self::assertSame(0, self::getContainer()->get(EntityManagerInterface::class)->getRepository(WebSession::class)->count());
    }

    public function testASessionLeftIdleIsNoLongerListed(): void
    {
        $client = self::createClient();
        UserFactory::createOne(['email' => 'user@example.com']);
        $this->login($client);
        $this->leave($client);
        self::mockTime('+2 hours');
        $this->login($client);

        self::assertCount(1, $this->api($client, 'GET', '/api/web/me/sessions')['sessions']);
    }

    public function testTheLastActivityIsRefreshedEveryFewMinutes(): void
    {
        $client = self::createClient();
        UserFactory::createOne(['email' => 'user@example.com']);
        $this->login($client);
        $before = $this->api($client, 'GET', '/api/web/me/sessions')['sessions'][0]['last_seen_at'];

        self::mockTime('+6 minutes');
        $this->api($client, 'GET', '/api/web/me');
        $after = $this->api($client, 'GET', '/api/web/me/sessions')['sessions'][0]['last_seen_at'];

        self::assertGreaterThan(new \DateTimeImmutable($before), new \DateTimeImmutable($after));
    }

    public function testASessionOpenedWithoutALoginGetsItsRow(): void
    {
        $client = self::createClient();
        $client->loginUser(UserFactory::createOne());

        $data = $this->api($client, 'GET', '/api/web/me/sessions');

        self::assertCount(1, $data['sessions']);
        self::assertTrue($data['sessions'][0]['current']);
    }

    /**
     * @param array<string, string> $server
     */
    private function login(KernelBrowser $client, string $email = 'user@example.com', bool $remember = false, array $server = []): void
    {
        $this->api($client, 'POST', '/api/web/login', ['username' => $email, 'password' => 'password', '_remember_me' => $remember], $server);
        self::assertResponseIsSuccessful();
    }

    /**
     * Puts this browser aside, leaving the client with no cookie, as a second browser would be.
     *
     * @return list<Cookie>
     */
    private function leave(KernelBrowser $client): array
    {
        $cookies = array_values($client->getCookieJar()->all());
        $client->getCookieJar()->clear();

        return $cookies;
    }

    /**
     * @param list<Cookie> $cookies
     */
    private function resume(KernelBrowser $client, array $cookies): void
    {
        $client->getCookieJar()->clear();
        foreach ($cookies as $cookie) {
            $client->getCookieJar()->set($cookie);
        }
    }

    private function expireSessionCookie(KernelBrowser $client): void
    {
        $client->getCookieJar()->expire($client->getContainer()->getParameter('session.storage.options')['name'] ?? 'MOCKSESSID');
    }
}

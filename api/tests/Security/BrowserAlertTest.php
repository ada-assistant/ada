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

namespace App\Tests\Security;

use App\Entity\User;
use App\Factory\UserFactory;
use App\Security\BrowserRecognition;
use App\Security\Sso\SsoAccountPolicy;
use App\Security\Sso\SsoIdentity;
use App\Tests\Audit\AuditTestTrait;
use App\Tests\Controller\Api\Web\WebApiTestTrait;
use App\Tests\Double\FakeSsoProvider;
use App\Tests\Security\Totp\TotpTestTrait;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\BrowserKit\Cookie;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use SymfonyCasts\Bundle\ResetPassword\ResetPasswordHelperInterface;
use Zenstruck\Foundry\Attribute\ResetDatabase;

#[ResetDatabase]
final class BrowserAlertTest extends WebTestCase
{
    use AuditTestTrait;
    use ClockSensitiveTrait;
    use TotpTestTrait;
    use WebApiTestTrait;

    private KernelBrowser $client;
    private User $user;

    protected function setUp(): void
    {
        FakeSsoProvider::reset();
        FakeSsoProvider::$configured = true;
        $this->client = self::createClient();
        $this->resetLimiters();
        $this->user = UserFactory::createOne(['email' => 'ada@example.test']);
    }

    protected function tearDown(): void
    {
        FakeSsoProvider::reset();
        parent::tearDown();
    }

    public function testTheFirstSignInOfAnAccountLearnsItsBrowserInSilence(): void
    {
        $this->login();

        self::assertSame(0, $this->alerts());
        self::assertSame(1, $this->knownBrowsers());
        $cookie = $this->client->getCookieJar()->get(BrowserRecognition::COOKIE, '/api/web');
        self::assertNotNull($cookie);
        self::assertTrue($cookie->isHttpOnly());
        self::assertSame('lax', $cookie->getSameSite());
        self::assertSame(['login.succeeded'], $this->actions());
        self::assertArrayNotHasKey('new_browser', $this->journal('login.succeeded')[0]['context']);
    }

    public function testASecondBrowserIsAnAlertAndMarkedInTheJournal(): void
    {
        $this->login();
        $this->otherBrowser();
        $this->login();

        self::assertSame(1, $this->alerts());
        self::assertSame(2, $this->knownBrowsers());
        self::assertTrue($this->journal('login.succeeded')[1]['context']['new_browser']);
    }

    public function testTheSameBrowserComingBackWithoutItsSessionIsNotAnAlert(): void
    {
        $this->login();
        $this->sameBrowserNewSession();
        $this->login();

        self::assertSame(0, $this->alerts());
        self::assertSame(1, $this->knownBrowsers());
    }

    public function testAnAlertAWrongPasswordOrAForgedCookieAreNotWhatTheyLookLike(): void
    {
        $this->login();
        $this->otherBrowser();
        $this->client->getCookieJar()->set(new Cookie(BrowserRecognition::COOKIE, 'not-a-token', null, '/api/web'));

        $this->login('nope');
        self::assertSame(0, $this->alerts());

        $this->login();
        self::assertSame(1, $this->alerts());
    }

    public function testTwoNewBrowsersInAFewMinutesGiveOneAlertAndTheUnannouncedOneStaysNew(): void
    {
        $this->login();
        $this->otherBrowser();
        $this->login();
        $this->otherBrowser();
        $this->login();

        self::assertSame(1, $this->alerts());
        self::assertSame(2, $this->knownBrowsers());

        $this->resetLimiters();
        $this->sameBrowserNewSession();
        $this->login();
        self::assertSame(2, $this->alerts());
        self::assertSame(3, $this->knownBrowsers());
    }

    public function testACookieThisInstanceNeverHandedOutIsNotAdopted(): void
    {
        $this->login();
        $this->otherBrowser();
        $planted = str_repeat('ab', 32);
        $this->client->getCookieJar()->set(new Cookie(BrowserRecognition::COOKIE, $planted, null, '/api/web'));
        $this->login();

        self::assertNotSame($planted, $this->client->getCookieJar()->get(BrowserRecognition::COOKIE, '/api/web')?->getValue());
        self::assertSame(0, (int) self::getContainer()->get(Connection::class)->fetchOne('SELECT COUNT(*) FROM known_browser WHERE token_hash = ?', [hash('sha256', $planted)]));
    }

    public function testABrowserSharedByTwoAccountsKeepsOneCookie(): void
    {
        UserFactory::createOne(['email' => 'grace@example.test']);
        $this->login();
        $cookie = $this->client->getCookieJar()->get(BrowserRecognition::COOKIE, '/api/web')?->getValue();
        $this->sameBrowserNewSession();
        $this->api($this->client, 'POST', '/api/web/login', ['username' => 'grace@example.test', 'password' => 'password']);

        self::assertSame($cookie, $this->client->getCookieJar()->get(BrowserRecognition::COOKIE, '/api/web')?->getValue());
        $this->sameBrowserNewSession();
        $this->login();
        self::assertSame(0, $this->alerts());
    }

    public function testAPasswordStillOwingACodeWarnsOnlyOnceTheCodeIsGiven(): void
    {
        $this->login();
        $secret = $this->enableTotp($this->user)['secret'];
        $this->otherBrowser();

        $this->login();
        self::assertSame(0, $this->alerts());

        $this->api($this->client, 'POST', '/api/web/login/totp', ['code' => $this->totpCode($secret)]);
        self::assertSame(1, $this->alerts());
    }

    public function testARememberMeReturnIsNotAnAlert(): void
    {
        $this->api($this->client, 'POST', '/api/web/login', ['username' => 'ada@example.test', 'password' => 'password', '_remember_me' => true]);
        $remember = $this->client->getCookieJar()->get('REMEMBERME');
        $this->client->getCookieJar()->clear();
        $this->client->getCookieJar()->set($remember);
        $this->api($this->client, 'GET', '/api/web/me');

        self::assertResponseIsSuccessful();
        self::assertSame(0, $this->alerts());
        self::assertSame(1, $this->knownBrowsers());
    }

    public function testConfirmingOnesIdentityIsNotAnAlert(): void
    {
        $this->login();
        $this->api($this->client, 'POST', '/api/web/login', ['username' => 'ada@example.test', 'password' => 'password'], ['HTTP_X_ADA_REAUTH' => '1']);
        self::assertSame(0, $this->alerts());
        self::assertSame(1, $this->knownBrowsers());
    }

    public function testAnSsoSignInFromANewBrowserIsAnAlert(): void
    {
        FakeSsoProvider::$policy = new SsoAccountPolicy(autoCreate: true);
        FakeSsoProvider::$identity = new SsoIdentity('fake', 'sub-9', 'new@example.test', true);
        $this->ssoSignIn();
        self::assertSame(0, $this->alerts());

        $this->otherBrowser();
        $this->ssoSignIn();
        self::assertSame(1, $this->alerts());
    }

    public function testAnSsoSignInAskedAsAReauthenticationWithoutASessionIsStillASignIn(): void
    {
        FakeSsoProvider::$policy = new SsoAccountPolicy(autoCreate: true);
        FakeSsoProvider::$identity = new SsoIdentity('fake', 'sub-9', 'new@example.test', true);
        $this->ssoSignIn();

        $this->otherBrowser();
        $this->ssoSignIn('?reauth=1');

        self::assertSame(1, $this->alerts());
        self::assertCount(2, $this->journal('login.succeeded'));
        self::assertSame([], $this->journal('login.reauthenticated'));
    }

    public function testAnAccountWithNoKnownBrowserLeftIsNotANewOne(): void
    {
        $this->login();
        $this->forgetBrowsers();

        $this->otherBrowser();
        $this->login();
        self::assertSame(1, $this->alerts());
        self::assertSame(1, $this->knownBrowsers());
    }

    public function testResettingThePasswordKeepsOnlyTheBrowserThatDidIt(): void
    {
        $this->login();
        $this->otherBrowser();
        $token = self::getContainer()->get(ResetPasswordHelperInterface::class)->generateResetToken($this->user)->getToken();
        $this->api($this->client, 'POST', '/api/web/reset-password/reset', ['token' => $token, 'password' => 'brand-new-password']);
        self::assertResponseStatusCodeSame(204);
        self::assertSame(1, $this->knownBrowsers());

        $this->api($this->client, 'POST', '/api/web/login', ['username' => 'ada@example.test', 'password' => 'brand-new-password']);
        self::assertSame(0, $this->newBrowserAlerts());

        $this->otherBrowser();
        $this->api($this->client, 'POST', '/api/web/login', ['username' => 'ada@example.test', 'password' => 'brand-new-password']);
        self::assertSame(1, $this->newBrowserAlerts());
    }

    public function testChangingThePasswordMakesTheOtherBrowsersNewAgain(): void
    {
        $this->login();
        $this->otherBrowser();
        $this->login();
        self::assertSame(2, $this->knownBrowsers());

        $this->api($this->client, 'POST', '/api/web/me/password', ['current_password' => 'password', 'password' => 'brand-new-password']);
        self::assertResponseStatusCodeSame(204);
        self::assertSame(1, $this->knownBrowsers());
    }

    public function testClosingTheOtherSessionsKeepsThisBrowserKnown(): void
    {
        $this->login();
        $this->otherBrowser();
        $this->login();
        $this->api($this->client, 'POST', '/api/web/me/sessions/revoke-others');
        self::assertResponseStatusCodeSame(204);

        self::assertSame(1, $this->knownBrowsers());
        $this->sameBrowserNewSession();
        $this->login();
        self::assertSame(1, $this->alerts());
    }

    private function forgetBrowsers(): void
    {
        self::getContainer()->get(BrowserRecognition::class)->forget($this->user);
    }

    private function otherBrowser(): void
    {
        $this->client->getCookieJar()->clear();
    }

    private function sameBrowserNewSession(): void
    {
        $cookie = $this->client->getCookieJar()->get(BrowserRecognition::COOKIE, '/api/web');
        $this->client->getCookieJar()->clear();
        $this->client->getCookieJar()->set($cookie);
    }

    private function alerts(): int
    {
        return (int) self::getContainer()->get(Connection::class)->fetchOne("SELECT COUNT(*) FROM notification WHERE kind = 'security'");
    }

    private function newBrowserAlerts(): int
    {
        return \count(array_filter($this->journal('login.succeeded'), static fn (array $line): bool => true === ($line['context']['new_browser'] ?? null)));
    }

    private function knownBrowsers(): int
    {
        return (int) self::getContainer()->get(Connection::class)->fetchOne('SELECT COUNT(*) FROM known_browser');
    }

    private function ssoSignIn(string $query = ''): void
    {
        $this->client->request('GET', '/api/web/login/sso/fake'.$query);
        $this->client->request('GET', '/api/web/login/sso/fake/callback?code=abc&state=abc');
    }

    private function login(string $password = 'password'): void
    {
        $this->api($this->client, 'POST', '/api/web/login', ['username' => 'ada@example.test', 'password' => $password]);
    }
}

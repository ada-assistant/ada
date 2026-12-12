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

use App\Factory\UserFactory;
use App\Tests\Controller\Api\Web\WebApiTestTrait;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Zenstruck\Foundry\Attribute\ResetDatabase;

#[ResetDatabase]
final class ReauthenticationTest extends WebTestCase
{
    use ClockSensitiveTrait;
    use WebApiTestTrait;

    private const array REAUTH = ['HTTP_X_ADA_REAUTH' => '1'];

    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        UserFactory::createOne(['email' => 'user@example.com']);
        UserFactory::createOne(['email' => 'other@example.com']);
    }

    public function testConfirmingThePasswordReopensGuardedRoutesWithASingleSession(): void
    {
        $this->login('user@example.com');
        self::mockTime('+901 seconds');
        $this->api($this->client, 'POST', '/api/web/me/sessions/revoke-others');
        self::assertResponseStatusCodeSame(403);

        $this->login('user@example.com', reauth: true);
        self::assertResponseIsSuccessful();

        $this->api($this->client, 'POST', '/api/web/me/sessions/revoke-others');
        self::assertResponseStatusCodeSame(204);
        self::assertCount(1, $this->api($this->client, 'GET', '/api/web/me/sessions')['sessions']);
    }

    public function testConfirmingKeepsARememberedSessionRemembered(): void
    {
        $this->login('user@example.com', remember: true);
        $before = $this->series();
        self::assertCount(1, $before);

        $this->login('user@example.com', reauth: true);

        self::assertResponseIsSuccessful();
        $after = $this->series();
        self::assertCount(1, $after);
        self::assertNotNull($this->client->getCookieJar()->get('REMEMBERME'));
        self::assertCount(1, $this->api($this->client, 'GET', '/api/web/me/sessions')['sessions']);
    }

    public function testConfirmingDoesNotRememberASessionThatWasNot(): void
    {
        $this->login('user@example.com');

        $this->login('user@example.com', reauth: true);

        self::assertNull($this->client->getCookieJar()->get('REMEMBERME'));
        self::assertSame([], $this->series());
    }

    public function testAnotherAccountCannotConfirm(): void
    {
        $this->login('user@example.com');

        $this->api($this->client, 'POST', '/api/web/login', ['username' => 'other@example.com', 'password' => 'password'], self::REAUTH);

        self::assertResponseStatusCodeSame(401);
        self::assertSame('user@example.com', $this->api($this->client, 'GET', '/api/web/me')['user']['email']);
    }

    public function testWithoutTheHeaderAnotherAccountStillSignsIn(): void
    {
        $this->login('user@example.com');

        $this->login('other@example.com');

        self::assertSame('other@example.com', $this->api($this->client, 'GET', '/api/web/me')['user']['email']);
    }

    public function testAWrongPasswordKeepsTheRememberMeSeries(): void
    {
        $this->login('user@example.com', remember: true);
        $series = $this->series();

        $this->api($this->client, 'POST', '/api/web/login', ['username' => 'user@example.com', 'password' => 'nope'], self::REAUTH);

        self::assertResponseStatusCodeSame(401);
        self::assertSame($series, $this->series());
        self::assertNotNull($this->client->getCookieJar()->get('REMEMBERME'));
    }

    public function testAWrongPasswordWithoutTheHeaderStillClearsTheSeries(): void
    {
        $this->login('user@example.com', remember: true);

        $this->api($this->client, 'POST', '/api/web/login', ['username' => 'user@example.com', 'password' => 'nope']);

        self::assertResponseStatusCodeSame(401);
        self::assertSame([], $this->series());
    }

    public function testTheSessionExposesWhatItCanConfirmWith(): void
    {
        $this->login('user@example.com');

        $methods = $this->api($this->client, 'GET', '/api/web/me')['sign_in_methods'];

        self::assertSame(['password' => true, 'passkey' => false, 'sso' => []], $methods);
    }

    private function login(string $email, bool $remember = false, bool $reauth = false): void
    {
        $this->api($this->client, 'POST', '/api/web/login', ['username' => $email, 'password' => 'password', '_remember_me' => $remember], $reauth ? self::REAUTH : []);
        self::assertResponseIsSuccessful();
    }

    /**
     * @return list<string>
     */
    private function series(): array
    {
        return self::getContainer()->get(Connection::class)->fetchFirstColumn('SELECT series FROM rememberme_token ORDER BY series');
    }
}

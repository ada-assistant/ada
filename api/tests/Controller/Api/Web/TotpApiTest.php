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

use App\Entity\User;
use App\Factory\UserFactory;
use App\Security\Totp\TotpManager;
use App\Tests\Security\Totp\TotpTestTrait;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\BrowserKit\Cookie;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Zenstruck\Foundry\Attribute\ResetDatabase;

#[ResetDatabase]
final class TotpApiTest extends WebTestCase
{
    use ClockSensitiveTrait;
    use TotpTestTrait;
    use WebApiTestTrait;

    private KernelBrowser $client;
    private User $user;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->user = UserFactory::createOne(['email' => 'user@example.com']);
        self::mockTime();
        // a real login: the routes below need the proof of a recent one
        $this->api($this->client, 'POST', '/api/web/login', ['username' => 'user@example.com', 'password' => 'password']);
    }

    public function testTheAppIsSetUpThenEnabledWithACode(): void
    {
        self::assertSame(['enabled' => false, 'enabled_at' => null, 'recovery_codes_left' => 0], $this->api($this->client, 'GET', '/api/web/me/totp'));

        $setup = $this->api($this->client, 'POST', '/api/web/me/totp/setup');
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('secret='.$setup['secret'], $setup['otpauth_uri']);
        self::assertFalse($this->api($this->client, 'GET', '/api/web/me/totp')['enabled']);

        $data = $this->api($this->client, 'POST', '/api/web/me/totp/enable', ['code' => '000000']);
        self::assertResponseStatusCodeSame(422);
        self::assertSame('code', $data['violations'][0]['propertyPath']);

        $data = $this->api($this->client, 'POST', '/api/web/me/totp/enable', ['code' => $this->totpCode($setup['secret'])]);
        self::assertResponseIsSuccessful();
        self::assertCount(10, $data['recovery_codes']);

        $status = $this->api($this->client, 'GET', '/api/web/me/totp');
        self::assertTrue($status['enabled']);
        self::assertNotNull($status['enabled_at']);
        self::assertSame(10, $status['recovery_codes_left']);
    }

    public function testEnablingTheAppSignsOutEveryOtherBrowser(): void
    {
        $here = $this->client->getCookieJar()->all();
        $this->client->getCookieJar()->clear();
        $this->api($this->client, 'POST', '/api/web/login', ['username' => 'user@example.com', 'password' => 'password', '_remember_me' => true]);
        $elsewhere = $this->client->getCookieJar()->all();
        $this->switchTo($here);

        $setup = $this->api($this->client, 'POST', '/api/web/me/totp/setup');
        $this->api($this->client, 'POST', '/api/web/me/totp/enable', ['code' => $this->totpCode($setup['secret'])]);
        self::assertResponseIsSuccessful();
        $this->api($this->client, 'GET', '/api/web/me');
        self::assertResponseIsSuccessful();

        $this->switchTo($elsewhere);
        $this->api($this->client, 'GET', '/api/web/me');
        self::assertResponseStatusCodeSame(401);
    }

    public function testAnEnabledAppCannotBeSetUpAgain(): void
    {
        $this->enableTotp($this->user);

        $data = $this->api($this->client, 'POST', '/api/web/me/totp/setup');

        self::assertResponseStatusCodeSame(409);
        self::assertSame('totp_enabled', $data['code']);
    }

    public function testRecoveryCodesAreIssuedAgain(): void
    {
        $data = $this->api($this->client, 'POST', '/api/web/me/totp/recovery-codes');
        self::assertResponseStatusCodeSame(409);
        self::assertSame('totp_disabled', $data['code']);

        $old = $this->enableTotp($this->user)['recovery_codes'];
        $data = $this->api($this->client, 'POST', '/api/web/me/totp/recovery-codes');

        self::assertResponseIsSuccessful();
        self::assertCount(10, $data['recovery_codes']);
        self::assertSame([], array_intersect($old, $data['recovery_codes']));
    }

    public function testTheAppIsRemoved(): void
    {
        $this->enableTotp($this->user);

        $this->api($this->client, 'DELETE', '/api/web/me/totp');

        self::assertResponseStatusCodeSame(204);
        self::assertFalse(self::getContainer()->get(TotpManager::class)->isEnabled($this->user));
    }

    public function testEveryChangeNeedsARecentLogin(): void
    {
        $this->enableTotp($this->user);
        self::mockTime('+901 seconds');

        foreach ([['POST', '/setup'], ['POST', '/enable'], ['POST', '/recovery-codes'], ['DELETE', '']] as [$method, $path]) {
            $data = $this->api($this->client, $method, '/api/web/me/totp'.$path, 'DELETE' === $method ? null : ['code' => '123456']);

            self::assertResponseStatusCodeSame(403, $method.' '.$path);
            self::assertSame('reauth_required', $data['code']);
        }

        self::assertTrue($this->api($this->client, 'GET', '/api/web/me/totp')['enabled']);
    }

    public function testEnablingIsRateLimited(): void
    {
        $this->api($this->client, 'POST', '/api/web/me/totp/setup');

        for ($i = 0; $i < 10; ++$i) {
            $this->api($this->client, 'POST', '/api/web/me/totp/enable', ['code' => '000000']);
            self::assertResponseStatusCodeSame(422);
        }

        $this->api($this->client, 'POST', '/api/web/me/totp/enable', ['code' => '000000']);
        self::assertResponseStatusCodeSame(429);
    }

    public function testItRequiresAuthentication(): void
    {
        $this->api($this->client, 'POST', '/api/web/logout');

        $this->api($this->client, 'GET', '/api/web/me/totp');

        self::assertResponseStatusCodeSame(401);
    }

    /**
     * @param array<Cookie> $cookies
     */
    private function switchTo(array $cookies): void
    {
        $this->client->getCookieJar()->clear();
        foreach ($cookies as $cookie) {
            $this->client->getCookieJar()->set($cookie);
        }
    }
}

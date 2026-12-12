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

namespace App\Tests\Security\Totp;

use App\Entity\User;
use App\Entity\WebSession;
use App\Factory\UserFactory;
use App\Tests\Controller\Api\Web\WebApiTestTrait;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use SymfonyCasts\Bundle\ResetPassword\ResetPasswordHelperInterface;
use Zenstruck\Foundry\Attribute\ResetDatabase;

#[ResetDatabase]
final class TotpLoginTest extends WebTestCase
{
    use ClockSensitiveTrait;
    use TotpTestTrait;
    use WebApiTestTrait;

    private KernelBrowser $client;
    private User $user;
    private string $secret;
    /** @var list<string> */
    private array $recoveryCodes;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->user = UserFactory::createOne(['email' => 'user@example.com']);
        ['secret' => $this->secret, 'recovery_codes' => $this->recoveryCodes] = $this->enableTotp($this->user);
    }

    public function testAPasswordAloneOpensNothing(): void
    {
        $data = $this->password();

        self::assertResponseIsSuccessful();
        self::assertSame(['user' => null, 'two_factor' => true], $data);
        self::assertNull($this->client->getCookieJar()->get('REMEMBERME'));
        self::assertSame(0, self::getContainer()->get(EntityManagerInterface::class)->getRepository(WebSession::class)->count());

        $this->api($this->client, 'GET', '/api/web/me');
        self::assertResponseStatusCodeSame(401);
        $this->api($this->client, 'GET', '/api/web/me/sessions');
        self::assertResponseStatusCodeSame(401);
    }

    public function testTheCodeCompletesTheLogin(): void
    {
        $this->password();

        $data = $this->code($this->totpCode($this->secret));

        self::assertResponseIsSuccessful();
        self::assertSame('user@example.com', $data['user']['email']);
        self::assertFalse($data['two_factor']);
        self::assertNotNull($this->client->getCookieJar()->get('REMEMBERME'));

        $sessions = $this->api($this->client, 'GET', '/api/web/me/sessions')['sessions'];
        self::assertCount(1, $sessions);
        self::assertSame('password', $sessions[0]['method']);
        // the code is a fresh proof of who is there
        $this->api($this->client, 'POST', '/api/web/me/sessions/revoke-others');
        self::assertResponseStatusCodeSame(204);
    }

    public function testRememberMeIsOnlyGrantedWhenAskedWithTheCode(): void
    {
        $this->password();

        $this->api($this->client, 'POST', '/api/web/login/totp', ['code' => $this->totpCode($this->secret)]);

        self::assertResponseIsSuccessful();
        self::assertNull($this->client->getCookieJar()->get('REMEMBERME'));
    }

    public function testAWrongCodeIsRefusedAndTheNextOneStillAccepted(): void
    {
        $this->password();

        $data = $this->code('000000');
        self::assertResponseStatusCodeSame(401);
        self::assertSame('This code is not valid.', $data['error']);
        $this->api($this->client, 'GET', '/api/web/me');
        self::assertResponseStatusCodeSame(401);

        $this->code($this->totpCode($this->secret));
        self::assertResponseIsSuccessful();
    }

    public function testACodeCannotBeUsedTwice(): void
    {
        $this->password();
        $code = $this->totpCode($this->secret);
        $this->code($code);
        self::assertResponseIsSuccessful();
        $this->api($this->client, 'POST', '/api/web/logout');

        $this->password();
        $this->code($code);

        self::assertResponseStatusCodeSame(401);
    }

    public function testARecoveryCodeSignsInOnce(): void
    {
        $this->password();
        $this->code($this->recoveryCodes[0]);
        self::assertResponseIsSuccessful();
        $this->api($this->client, 'POST', '/api/web/logout');

        $this->password();
        $this->code($this->recoveryCodes[0]);

        self::assertResponseStatusCodeSame(401);
    }

    public function testACodeWithoutThePasswordStepIsRefused(): void
    {
        $data = $this->code($this->totpCode($this->secret));

        self::assertResponseStatusCodeSame(401);
        self::assertSame('This sign-in took too long. Enter your password again.', $data['error']);
    }

    public function testThePasswordStepExpires(): void
    {
        $this->password();
        self::mockTime('+301 seconds');

        $this->code($this->totpCode($this->secret));

        self::assertResponseStatusCodeSame(401);
    }

    public function testCodesCannotBeTriedWithoutEnd(): void
    {
        $this->password();
        for ($i = 0; $i < 5; ++$i) {
            $this->code('000000');
            self::assertResponseStatusCodeSame(401);
        }

        $this->code($this->totpCode($this->secret));

        self::assertResponseStatusCodeSame(401);
    }

    public function testARememberMeReturnDoesNotAskForACode(): void
    {
        $this->password();
        $this->code($this->totpCode($this->secret));
        $this->client->getCookieJar()->expire($this->client->getContainer()->getParameter('session.storage.options')['name'] ?? 'MOCKSESSID');

        $this->api($this->client, 'GET', '/api/web/me');

        self::assertResponseIsSuccessful();
    }

    public function testAbandoningTheCodeOfAReauthenticationLeavesTheSessionAsItWas(): void
    {
        $this->password();
        $this->code($this->totpCode($this->secret));
        self::mockTime('+901 seconds');

        $data = $this->api($this->client, 'POST', '/api/web/login', ['username' => 'user@example.com', 'password' => 'password'], ['HTTP_X_ADA_REAUTH' => '1']);

        self::assertTrue($data['two_factor']);
        $this->api($this->client, 'GET', '/api/web/me');
        self::assertResponseIsSuccessful();
        $data = $this->api($this->client, 'POST', '/api/web/me/sessions/revoke-others');
        self::assertResponseStatusCodeSame(403);
        self::assertSame('reauth_required', $data['code']);

        $this->api($this->client, 'POST', '/api/web/login/totp', ['code' => $this->totpCode($this->secret)], ['HTTP_X_ADA_REAUTH' => '1']);
        self::assertResponseIsSuccessful();
        $this->api($this->client, 'POST', '/api/web/me/sessions/revoke-others');
        self::assertResponseStatusCodeSame(204);
    }

    public function testAPasswordResetLeavesTheAppInPlace(): void
    {
        $token = self::getContainer()->get(ResetPasswordHelperInterface::class)->generateResetToken($this->user)->getToken();
        $this->api($this->client, 'POST', '/api/web/reset-password/reset', ['token' => $token, 'password' => 'brand-new-password']);
        self::assertResponseStatusCodeSame(204);

        $data = $this->api($this->client, 'POST', '/api/web/login', ['username' => 'user@example.com', 'password' => 'brand-new-password']);

        self::assertTrue($data['two_factor']);
    }

    public function testAUserWithoutAnAppSignsInWithThePasswordAlone(): void
    {
        UserFactory::createOne(['email' => 'plain@example.com']);

        $data = $this->api($this->client, 'POST', '/api/web/login', ['username' => 'plain@example.com', 'password' => 'password']);

        self::assertResponseIsSuccessful();
        self::assertFalse($data['two_factor']);
        self::assertSame('plain@example.com', $data['user']['email']);
    }

    /**
     * @return array<string, mixed>
     */
    private function password(): array
    {
        return $this->api($this->client, 'POST', '/api/web/login', ['username' => 'user@example.com', 'password' => 'password', '_remember_me' => true]);
    }

    /**
     * @return array<string, mixed>
     */
    private function code(string $code): array
    {
        return $this->api($this->client, 'POST', '/api/web/login/totp', ['code' => $code, '_remember_me' => true]);
    }
}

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

namespace App\Tests\Audit;

use App\Entity\User;
use App\Entity\UserDevice;
use App\Factory\UserFactory;
use App\Security\Sso\SsoAccountPolicy;
use App\Security\Sso\SsoIdentity;
use App\Tests\Controller\Api\Web\WebApiTestTrait;
use App\Tests\Double\FakeSsoProvider;
use App\Tests\Security\Totp\TotpTestTrait;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Zenstruck\Foundry\Attribute\ResetDatabase;

#[ResetDatabase]
final class LoginAuditTest extends WebTestCase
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

    public function testASignInAndASignOutAreRecorded(): void
    {
        $this->login();
        $this->api($this->client, 'GET', '/api/web/me');
        $this->api($this->client, 'POST', '/api/web/logout');

        self::assertSame(['login.succeeded', 'logout'], $this->actions());
        $row = $this->journal()[0];
        self::assertSame(['success', $this->user->getId(), 'ada@example.test', null, 'web', ['method' => 'password']], [$row['outcome'], $row['actor_id'], $row['actor_label'], $row['subject_id'], $row['origin'], $row['context']]);
    }

    public function testAWrongPasswordNamesTheAccountItAimedAt(): void
    {
        $this->login('nope');

        $row = $this->journal('login.failed')[0];
        self::assertSame(['failure', null, null, $this->user->getId()], [$row['outcome'], $row['actor_id'], $row['actor_label'], $row['subject_id']]);
        self::assertSame(['method' => 'password', 'reason' => 'bad_credentials'], $row['context']);
    }

    public function testAnUnknownIdentifierIsNeverKept(): void
    {
        $this->login('nope', 'hunter2-my-password');

        $row = $this->journal('login.failed')[0];
        self::assertNull($row['subject_id']);
        self::assertStringNotContainsString('hunter2', json_encode($this->journal(), \JSON_THROW_ON_ERROR));
    }

    public function testABlockedAccountAndAThrottledOneSayWhy(): void
    {
        UserFactory::createOne(['email' => 'blocked@example.test', 'isBlocked' => true]);
        $this->login('password', 'blocked@example.test');
        for ($i = 0; $i < 6; ++$i) {
            $this->login('nope');
        }

        $rows = $this->journal('login.failed');
        self::assertSame('blocked', $rows[0]['context']['reason']);
        self::assertSame('throttled', $rows[6]['context']['reason']);
        self::assertSame($this->user->getId(), $rows[6]['subject_id']);
    }

    public function testWhatOneAddressMayWriteByFailingIsBounded(): void
    {
        for ($i = 0; $i < 35; ++$i) {
            $this->login('nope', 'nobody'.$i.'@example.test');
        }

        self::assertCount(30, $this->journal('login.failed'));

        // what nobody's identifiers spent is not the budget of a real account
        $this->login('nope');
        self::assertSame($this->user->getId(), $this->journal('login.failed')[30]['subject_id']);
    }

    public function testAPasswordStillOwingACodeIsNotASignIn(): void
    {
        $secret = $this->enableTotp($this->user)['secret'];

        $this->login();
        self::assertSame(['login.challenged'], $this->actions());
        self::assertSame(['method' => 'password'], $this->journal('login.challenged')[0]['context']);
        self::assertSame($this->user->getId(), $this->journal('login.challenged')[0]['actor_id']);

        $this->api($this->client, 'POST', '/api/web/login/totp', ['code' => '000000']);
        self::assertSame(['method' => 'totp', 'reason' => 'bad_code'], $this->journal('login.failed')[0]['context']);
        self::assertSame($this->user->getId(), $this->journal('login.failed')[0]['subject_id']);

        $this->api($this->client, 'POST', '/api/web/login/totp', ['code' => $this->totpCode($secret)]);
        self::assertSame(['method' => 'totp'], $this->journal('login.succeeded')[0]['context']);
    }

    public function testConfirmingOnesIdentityIsAReauthentication(): void
    {
        $this->login();

        $this->api($this->client, 'POST', '/api/web/login', ['username' => 'ada@example.test', 'password' => 'password'], ['HTTP_X_ADA_REAUTH' => '1']);

        self::assertSame(['login.succeeded', 'login.reauthenticated'], $this->actions());
    }

    public function testARememberMeCookieComingBackIsNotASignIn(): void
    {
        $this->api($this->client, 'POST', '/api/web/login', ['username' => 'ada@example.test', 'password' => 'password', '_remember_me' => true]);
        $cookie = $this->client->getCookieJar()->get('REMEMBERME');
        self::assertNotNull($cookie);
        $this->client->getCookieJar()->clear();
        $this->client->getCookieJar()->set($cookie);

        $this->api($this->client, 'GET', '/api/web/me');

        self::assertResponseIsSuccessful();
        self::assertSame(['login.succeeded'], $this->actions());
    }

    public function testARequestOfATerminalIsNotASignIn(): void
    {
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $device = (new UserDevice())->setUser($em->find(User::class, $this->user->getId()))->setName('laptop')->setSlug('laptop')->setPlatform('darwin-arm64')->setTokenHash(hash('sha256', 'ada_secret'));
        $em->persist($device);
        $em->flush();

        $this->client->request('GET', '/api/cli/conversations', server: ['HTTP_AUTHORIZATION' => 'Bearer ada_secret']);

        self::assertResponseIsSuccessful();
        self::assertSame([], $this->actions());
    }

    public function testAnSsoSignInAndARefusedOneNameTheProvider(): void
    {
        FakeSsoProvider::$policy = new SsoAccountPolicy(autoCreate: true);
        FakeSsoProvider::$identity = new SsoIdentity('fake', 'sub-9', 'new@example.test', true);
        $this->ssoSignIn();

        self::assertSame(['identity.linked', 'account.created', 'login.succeeded'], $this->actions());
        self::assertSame(['method' => 'sso', 'provider' => 'fake'], $this->journal('login.succeeded')[0]['context']);

        $this->client->getCookieJar()->clear();
        FakeSsoProvider::$identity = new SsoIdentity('fake', 'sub-10', 'ada@example.test', true);
        $this->ssoSignIn();

        self::assertSame(['method' => 'sso', 'provider' => 'fake', 'reason' => 'sso_link_required'], $this->journal('login.failed')[0]['context']);
    }

    private function ssoSignIn(): void
    {
        $this->client->request('GET', '/api/web/login/sso/fake');
        $this->client->request('GET', '/api/web/login/sso/fake/callback?code=abc&state=abc');
    }

    private function login(string $password = 'password', string $username = 'ada@example.test'): void
    {
        $this->api($this->client, 'POST', '/api/web/login', ['username' => $username, 'password' => $password]);
    }
}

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
use App\Entity\UserIdentity;
use App\Factory\UserFactory;
use App\Tests\Controller\Api\Web\WebApiTestTrait;
use App\Tests\Security\Totp\TotpTestTrait;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Zenstruck\Foundry\Attribute\ResetDatabase;

#[ResetDatabase]
final class AccountAuditTest extends WebTestCase
{
    use AuditTestTrait;
    use ClockSensitiveTrait;
    use TotpTestTrait;
    use WebApiTestTrait;

    private KernelBrowser $client;
    private User $user;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->resetLimiters();
        $this->user = UserFactory::createOne(['email' => 'ada@example.test']);
        self::mockTime();
        $this->api($this->client, 'POST', '/api/web/login', ['username' => 'ada@example.test', 'password' => 'password']);
    }

    public function testAChangedPasswordAndAddressAreRecorded(): void
    {
        $this->api($this->client, 'POST', '/api/web/me/password', ['current_password' => 'password', 'password' => 'a-much-longer-password-42']);
        self::assertResponseIsSuccessful();
        $this->api($this->client, 'PATCH', '/api/web/me', ['first_name' => 'Ada']);
        $this->api($this->client, 'PATCH', '/api/web/me', ['email' => 'new@example.test']);
        self::assertResponseIsSuccessful();

        self::assertSame(['login.succeeded', 'password.changed', 'email.changed'], $this->actions());
    }

    public function testTheAuthenticatorAppIsRecordedOnlyWhenSomethingChanged(): void
    {
        $this->api($this->client, 'DELETE', '/api/web/me/totp');

        $secret = $this->api($this->client, 'POST', '/api/web/me/totp/setup')['secret'];
        $this->api($this->client, 'POST', '/api/web/me/totp/enable', ['code' => $this->totpCode($secret)]);
        $this->api($this->client, 'POST', '/api/web/me/totp/recovery-codes');
        $this->api($this->client, 'DELETE', '/api/web/me/totp');

        self::assertSame(['login.succeeded', 'totp.enabled', 'totp.recovery_regenerated', 'totp.disabled'], $this->actions());
        self::assertStringNotContainsString($secret, json_encode($this->journal(), \JSON_THROW_ON_ERROR));
    }

    public function testClosedSessionsAreRecorded(): void
    {
        $id = (int) self::getContainer()->get(Connection::class)->fetchOne('SELECT id FROM web_session');
        $this->client->getCookieJar()->clear();
        $this->api($this->client, 'POST', '/api/web/login', ['username' => 'ada@example.test', 'password' => 'password']);

        $this->api($this->client, 'DELETE', '/api/web/me/sessions/'.$id);
        $this->api($this->client, 'POST', '/api/web/me/sessions/revoke-others');

        self::assertSame((string) $id, $this->journal('session.closed')[0]['target_id']);
        self::assertCount(1, $this->journal('sessions.closed_others'));
    }

    public function testADetachedIdentityIsRecorded(): void
    {
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $link = new UserIdentity($em->find(User::class, $this->user->getId()), 'fake', 'sub-1');
        $em->persist($link);
        $em->flush();

        $this->api($this->client, 'DELETE', '/api/web/me/identities/'.$link->getId());

        self::assertSame(['provider' => 'fake'], $this->journal('identity.unlinked')[0]['context']);
    }
}

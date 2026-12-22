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

namespace App\Tests\Controller\Api\Web\Admin;

use App\Entity\User;
use App\Entity\UserTokenUsage;
use App\Entity\WebSession;
use App\Enum\WebSessionMethod;
use App\Factory\UserFactory;
use App\Repository\UserRepository;
use App\Security\Totp\TotpManager;
use App\Tests\Controller\Api\Web\WebApiTestTrait;
use Doctrine\ORM\EntityManagerInterface;
use OTPHP\TOTP;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Clock\NativeClock;
use Zenstruck\Foundry\Attribute\ResetDatabase;

#[ResetDatabase]
final class AdminUserApiTest extends WebTestCase
{
    use WebApiTestTrait;

    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = self::createClient();
    }

    public function testAnAnonymousVisitorIsRefused(): void
    {
        $this->api($this->client, 'GET', '/api/web/admin/users');

        self::assertResponseStatusCodeSame(401);
    }

    public function testAnOrdinaryAccountIsForbidden(): void
    {
        UserFactory::createOne(['email' => 'user@example.com']);
        $this->signIn('user@example.com');

        $problem = $this->api($this->client, 'GET', '/api/web/admin/users');
        self::assertResponseStatusCodeSame(403);
        self::assertSame('forbidden', $problem['code']);

        $this->api($this->client, 'POST', '/api/web/admin/users', ['email' => 'new@example.com']);
        self::assertResponseStatusCodeSame(403);
        self::assertNull($this->users()->findOneByEmail('new@example.com'));
    }

    public function testAWriteNeedsFreshCredentialsAndAReadDoesNot(): void
    {
        $admin = UserFactory::createOne(['roles' => [User::ROLE_ADMIN]]);
        // loginUser() opens a session nobody typed credentials for, like a remember-me cookie does
        $this->client->loginUser($admin);

        $this->api($this->client, 'GET', '/api/web/admin/users');
        self::assertResponseIsSuccessful();

        $problem = $this->api($this->client, 'POST', '/api/web/admin/users', ['email' => 'new@example.com']);
        self::assertResponseStatusCodeSame(403);
        self::assertSame('reauth_required', $problem['code']);
        self::assertNull($this->users()->findOneByEmail('new@example.com'));

        // the router decodes a path before matching it: an escaped letter reaches the same controller
        $problem = $this->api($this->client, 'POST', '/api/web/%61dmin/users', ['email' => 'new@example.com']);
        self::assertResponseStatusCodeSame(403);
        self::assertSame('reauth_required', $problem['code']);
        self::assertNull($this->users()->findOneByEmail('new@example.com'));
    }

    public function testTheListCarriesTheUsageOfTheMonthAndWritesNothing(): void
    {
        $this->signInAsAdmin();
        $spender = UserFactory::createOne(['email' => 'spender@example.com', 'firstName' => 'Grace', 'lastName' => 'Hopper']);
        $stale = UserFactory::createOne(['email' => 'stale@example.com', 'isBlocked' => true]);
        $em = $this->em();
        $em->persist((new UserTokenUsage($em->getReference(User::class, $spender->getId()), (new \DateTimeImmutable('first day of this month'))->format('Y-m')))->setInputTokens(120)->setOutputTokens(30));
        $em->persist((new UserTokenUsage($em->getReference(User::class, $stale->getId()), '2001-01'))->setInputTokens(999));
        $em->flush();
        $rows = (int) $em->getConnection()->fetchOne('SELECT COUNT(*) FROM user_token_usage');

        $list = $this->api($this->client, 'GET', '/api/web/admin/users?sort=email');

        self::assertResponseIsSuccessful();
        self::assertSame(['boss@example.com', 'spender@example.com', 'stale@example.com'], array_column($list['users'], 'email'));
        $byEmail = array_column($list['users'], null, 'email');
        self::assertSame([120, 30], [$byEmail['spender@example.com']['input_used'], $byEmail['spender@example.com']['output_used']]);
        // a row of an earlier month is zero, and stays as it is
        self::assertSame(0, $byEmail['stale@example.com']['input_used']);
        self::assertTrue($byEmail['boss@example.com']['is_admin']);
        self::assertNotNull($byEmail['boss@example.com']['last_seen_at']);
        self::assertSame($rows, (int) $em->getConnection()->fetchOne('SELECT COUNT(*) FROM user_token_usage'));
        self::assertSame(999, (int) $em->getConnection()->fetchOne('SELECT input_tokens FROM user_token_usage WHERE user_id = ?', [$stale->getId()]));

        self::assertSame(['spender@example.com'], array_column($this->api($this->client, 'GET', '/api/web/admin/users?q=HOPP')['users'], 'email'));
        self::assertSame(['stale@example.com'], array_column($this->api($this->client, 'GET', '/api/web/admin/users?status=blocked')['users'], 'email'));
        self::assertSame(['boss@example.com'], array_column($this->api($this->client, 'GET', '/api/web/admin/users?status=admin')['users'], 'email'));
        // a wildcard typed in the search is a character, not a pattern
        self::assertSame([], $this->api($this->client, 'GET', '/api/web/admin/users?q=%25')['users']);
    }

    public function testItCreatesAnAccountAndMailsItsOwner(): void
    {
        $this->signInAsAdmin();

        $created = $this->api($this->client, 'POST', '/api/web/admin/users', ['email' => 'New@Example.com', 'first_name' => 'Ada', 'input_quota' => 42]);

        self::assertResponseStatusCodeSame(201);
        self::assertTrue($created['email_sent']);
        self::assertSame('new@example.com', $created['user']['email']);
        self::assertSame(42, $created['user']['input_quota']);
        self::assertFalse($created['user']['sign_in']['has_password']);
        self::assertEmailCount(1);

        $problem = $this->api($this->client, 'POST', '/api/web/admin/users', ['email' => 'new@example.com']);
        self::assertResponseStatusCodeSame(422);
        self::assertSame('email', $problem['violations'][0]['propertyPath']);
    }

    public function testItEditsAnAccount(): void
    {
        $this->signInAsAdmin();
        $user = UserFactory::createOne(['email' => 'user@example.com']);

        $updated = $this->api($this->client, 'PATCH', '/api/web/admin/users/'.$user->getId(), ['last_name' => 'Lovelace', 'output_quota' => 7, 'is_admin' => true]);

        self::assertResponseIsSuccessful();
        self::assertSame('Lovelace', $updated['last_name']);
        self::assertSame(7, $updated['output_quota']);
        self::assertTrue($updated['is_admin']);
    }

    public function testBlockingAndChangingTheRoleCloseTheSessions(): void
    {
        $this->signInAsAdmin();
        $user = UserFactory::createOne(['email' => 'user@example.com']);

        $this->openSession($user);
        $blocked = $this->api($this->client, 'POST', \sprintf('/api/web/admin/users/%d/block', $user->getId()));
        self::assertTrue($blocked['is_blocked']);
        self::assertSame(0, $this->sessionsOf($user));

        $this->api($this->client, 'POST', \sprintf('/api/web/admin/users/%d/unblock', $user->getId()));
        $this->openSession($user);
        $this->api($this->client, 'PATCH', '/api/web/admin/users/'.$user->getId(), ['is_admin' => true]);
        self::assertSame(0, $this->sessionsOf($user));
    }

    public function testAnAdministratorCannotBlockDemoteOrDeleteItself(): void
    {
        $admin = $this->signInAsAdmin();
        UserFactory::createOne(['roles' => [User::ROLE_ADMIN]]);

        foreach ([
            ['POST', \sprintf('/api/web/admin/users/%d/block', $admin->getId()), null],
            ['PATCH', '/api/web/admin/users/'.$admin->getId(), ['is_admin' => false]],
            ['DELETE', '/api/web/admin/users/'.$admin->getId(), null],
        ] as [$method, $uri, $body]) {
            $problem = $this->api($this->client, $method, $uri, $body);
            self::assertResponseStatusCodeSame(409, $uri);
            self::assertSame('self_action', $problem['code']);
        }
    }

    public function testItDeletesAnotherAccount(): void
    {
        $this->signInAsAdmin();
        $peer = UserFactory::createOne(['email' => 'peer@example.com', 'roles' => [User::ROLE_ADMIN]]);

        $this->api($this->client, 'DELETE', '/api/web/admin/users/'.$peer->getId());
        self::assertResponseStatusCodeSame(204);
        self::assertNull($this->users()->findOneByEmail('peer@example.com'));
    }

    public function testItResetsTheQuotaAndRemovesTheAuthenticatorApp(): void
    {
        $this->signInAsAdmin();
        $user = UserFactory::createOne(['email' => 'user@example.com']);
        $em = $this->em();
        $em->persist((new UserTokenUsage($em->getReference(User::class, $user->getId()), (new \DateTimeImmutable('first day of this month'))->format('Y-m')))->setInputTokens(500));
        $em->flush();

        $reset = $this->api($this->client, 'POST', \sprintf('/api/web/admin/users/%d/reset-quota', $user->getId()));
        self::assertSame(0, $reset['input_used']);

        // the request above rebooted the kernel: a fresh manager, and the account read through it
        $em = $this->em();
        $owner = $em->find(User::class, $user->getId());
        $totp = self::getContainer()->get(TotpManager::class);
        $totp->confirmSetup($owner, TOTP::createFromSecret($totp->beginSetup($owner)['secret'], new NativeClock())->now());
        $em->flush();

        $after = $this->api($this->client, 'DELETE', \sprintf('/api/web/admin/users/%d/totp', $user->getId()));

        self::assertResponseIsSuccessful();
        self::assertFalse($after['sign_in']['totp']);
        // the account is told it lost a protection
        self::assertSame(1, (int) $em->getConnection()->fetchOne('SELECT COUNT(*) FROM notification WHERE owner_id = ?', [$user->getId()]));
        self::assertEmailCount(1);
        self::assertEmailAddressContains(self::getMailerMessage(), 'to', 'user@example.com');
    }

    public function testANewEmailIsAnnouncedToThePreviousAddressAndAnotherChangeIsNot(): void
    {
        $this->signInAsAdmin();
        $user = UserFactory::createOne(['email' => 'user@example.com']);
        $url = \sprintf('/api/web/admin/users/%d', $user->getId());

        $this->api($this->client, 'PATCH', $url, ['first_name' => 'Ada']);
        self::assertResponseIsSuccessful();
        self::assertEmailCount(0);

        $this->api($this->client, 'PATCH', $url, ['email' => 'moved@example.com']);
        self::assertResponseIsSuccessful();
        self::assertEmailCount(1);
        self::assertEmailAddressContains(self::getMailerMessage(), 'to', 'user@example.com');
        self::assertEmailTextBodyContains(self::getMailerMessage(), 'An administrator changed');
    }

    public function testAnUnknownAccountIsNotFound(): void
    {
        $this->signInAsAdmin();

        $this->api($this->client, 'GET', '/api/web/admin/users/999999');

        self::assertResponseStatusCodeSame(404);
    }

    private function signInAsAdmin(): User
    {
        $admin = UserFactory::createOne(['email' => 'boss@example.com', 'roles' => [User::ROLE_ADMIN]]);
        $this->signIn('boss@example.com');

        return $admin;
    }

    // a real login: loginUser() bypasses the firewall, and with it the freshness of the credentials
    private function signIn(string $email): void
    {
        $this->api($this->client, 'POST', '/api/web/login', ['username' => $email, 'password' => 'password']);
        self::assertResponseIsSuccessful();
    }

    private function openSession(User $user): void
    {
        $em = $this->em();
        $em->persist(new WebSession($em->getReference(User::class, $user->getId()), hash('sha256', random_bytes(8)), WebSessionMethod::PASSWORD, new \DateTimeImmutable()));
        $em->flush();
    }

    private function sessionsOf(User $user): int
    {
        return (int) $this->em()->getConnection()->fetchOne('SELECT COUNT(*) FROM web_session WHERE owner_id = ?', [$user->getId()]);
    }

    private function users(): UserRepository
    {
        return self::getContainer()->get(UserRepository::class);
    }

    private function em(): EntityManagerInterface
    {
        return self::getContainer()->get(EntityManagerInterface::class);
    }
}

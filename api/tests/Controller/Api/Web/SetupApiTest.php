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
use App\Repository\UserRepository;
use App\Security\SetupWindow;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Console\Tester\CommandTester;
use Zenstruck\Foundry\Attribute\ResetDatabase;

#[ResetDatabase]
final class SetupApiTest extends WebTestCase
{
    use WebApiTestTrait;

    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        self::getContainer()->get('cache.rate_limiter')->clear();
        self::getContainer()->get('cache.app')->clear();
    }

    public function testAnInstanceWithoutAnAccountAsksForOne(): void
    {
        self::assertSame(['required' => true], $this->api($this->client, 'GET', '/api/web/setup'));

        UserFactory::createOne();

        self::assertSame(['required' => false], $this->api($this->client, 'GET', '/api/web/setup'));
    }

    public function testTheTokenCreatesTheFirstAdministratorOnce(): void
    {
        $token = $this->token();

        $this->api($this->client, 'POST', '/api/web/setup', $this->body($token));

        self::assertResponseStatusCodeSame(201);
        $user = self::getContainer()->get(UserRepository::class)->findOneByEmail('boss@example.com');
        self::assertNotNull($user);
        self::assertContains(User::ROLE_ADMIN, $user->getRoles());
        self::assertSame('web', self::getContainer()->get(Connection::class)->fetchOne("SELECT origin FROM audit_event WHERE action = 'admin.user_created'"));
        self::assertFalse(self::getContainer()->get(SetupWindow::class)->accepts($token));

        // no session was opened, and the password works on the login page
        $this->api($this->client, 'GET', '/api/web/admin/status');
        self::assertResponseStatusCodeSame(401);
        $this->api($this->client, 'POST', '/api/web/login', ['username' => 'boss@example.com', 'password' => 'correct horse']);
        self::assertResponseIsSuccessful();
    }

    public function testAWrongOrReplacedTokenIsRefused(): void
    {
        $first = $this->token();
        $this->token();

        foreach ([$first, 'nope', ''] as $token) {
            $problem = $this->api($this->client, 'POST', '/api/web/setup', $this->body($token));
            self::assertResponseStatusCodeSame(403);
            self::assertSame('setup_token_invalid', $problem['code']);
        }
        self::assertSame(0, self::getContainer()->get(UserRepository::class)->count([]));
    }

    public function testAnyAccountClosesTheWindowWhateverTheToken(): void
    {
        $token = $this->token();
        UserFactory::createOne();

        foreach ([$token, 'nope'] as $sent) {
            $problem = $this->api($this->client, 'POST', '/api/web/setup', $this->body($sent));
            self::assertResponseStatusCodeSame(409);
            self::assertSame('setup_closed', $problem['code']);
        }
    }

    public function testAWeakPasswordIsRefused(): void
    {
        $problem = $this->api($this->client, 'POST', '/api/web/setup', ['password' => 'short'] + $this->body($this->token()));

        self::assertResponseStatusCodeSame(422);
        self::assertSame(['password'], array_column($problem['violations'], 'propertyPath'));
    }

    public function testAnotherSiteCannotCreateTheAccount(): void
    {
        $this->api($this->client, 'POST', '/api/web/setup', $this->body($this->token()), ['HTTP_SEC_FETCH_SITE' => 'cross-site']);

        self::assertResponseStatusCodeSame(403);
        self::assertSame(0, self::getContainer()->get(UserRepository::class)->count([]));
    }

    public function testTheCommandPrintsTheAddressOnlyWhileThereIsNoAccount(): void
    {
        $tester = new CommandTester((new Application(self::$kernel))->find('ada:setup:token'));

        $tester->execute([]);
        self::assertSame(1, preg_match('~/setup#token=([0-9a-f]{64})~', $tester->getDisplay(), $matches));
        self::assertTrue(self::getContainer()->get(SetupWindow::class)->accepts($matches[1]));

        UserFactory::createOne();
        $tester->execute([]);
        self::assertStringNotContainsString('token=', $tester->getDisplay());
    }

    private function token(): string
    {
        return self::getContainer()->get(SetupWindow::class)->issueToken();
    }

    /** @return array<string, string> */
    private function body(string $token): array
    {
        return ['token' => $token, 'email' => 'boss@example.com', 'password' => 'correct horse', 'first_name' => 'Ada', 'last_name' => 'Boss'];
    }
}

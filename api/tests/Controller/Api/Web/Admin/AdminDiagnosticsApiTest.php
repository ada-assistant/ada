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
use App\Factory\UserFactory;
use App\Tests\Controller\Api\Web\WebApiTestTrait;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Zenstruck\Foundry\Attribute\ResetDatabase;

#[ResetDatabase]
final class AdminDiagnosticsApiTest extends WebTestCase
{
    use WebApiTestTrait;

    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        self::getContainer()->get('cache.rate_limiter')->clear();
    }

    public function testOnlyAnAdministratorDiagnoses(): void
    {
        $this->api($this->client, 'GET', '/api/web/admin/diagnostics');
        self::assertResponseStatusCodeSame(401);

        UserFactory::createOne(['email' => 'user@example.com']);
        $this->signIn('user@example.com');
        $this->api($this->client, 'GET', '/api/web/admin/diagnostics');
        self::assertResponseStatusCodeSame(403);
        $this->api($this->client, 'POST', '/api/web/admin/diagnostics/mail');
        self::assertResponseStatusCodeSame(403);
    }

    public function testATryNeedsFreshCredentials(): void
    {
        $this->client->loginUser(UserFactory::createOne(['roles' => [User::ROLE_ADMIN]]));

        $problem = $this->api($this->client, 'POST', '/api/web/admin/diagnostics/mail');

        self::assertResponseStatusCodeSame(403);
        self::assertSame('reauth_required', $problem['code']);
    }

    public function testTheFindingsSayWhatIsMissingWithoutQuotingAValue(): void
    {
        $this->signInAsAdmin();

        $data = $this->api($this->client, 'GET', '/api/web/admin/diagnostics');

        $findings = array_column($data['findings'], null, 'id');
        self::assertSame('warning', $findings['mailer']['level']);
        self::assertArrayHasKey('encryption_key', $findings);
        self::assertContains('version', array_keys($findings));
        self::assertNotSame([], $data['models']);
        self::assertSame(0, $data['push_subscriptions']);
        $body = (string) $this->client->getResponse()->getContent();
        self::assertStringNotContainsString('null://', $body);
        self::assertStringNotContainsString('api_key', $body);
    }

    public function testTheTriesAnswerWithAVerdict(): void
    {
        $this->signInAsAdmin();

        $mail = $this->api($this->client, 'POST', '/api/web/admin/diagnostics/mail');
        self::assertResponseIsSuccessful();
        self::assertTrue($mail['ok']);

        // no subscription: nothing accepted the push, and nothing failed
        $push = $this->api($this->client, 'POST', '/api/web/admin/diagnostics/push');
        self::assertFalse($push['ok']);
        self::assertNull($push['error_class']);

        $this->api($this->client, 'POST', '/api/web/admin/diagnostics/models/nothing');
        self::assertResponseStatusCodeSame(404);
    }

    public function testTheTriesAreLimited(): void
    {
        $this->signInAsAdmin();

        for ($i = 0; $i < 20; ++$i) {
            $this->api($this->client, 'POST', '/api/web/admin/diagnostics/push');
        }
        $this->api($this->client, 'POST', '/api/web/admin/diagnostics/push');

        self::assertResponseStatusCodeSame(429);
    }

    private function signInAsAdmin(): void
    {
        UserFactory::createOne(['email' => 'boss@example.com', 'roles' => [User::ROLE_ADMIN]]);
        $this->signIn('boss@example.com');
    }

    private function signIn(string $email): void
    {
        $this->api($this->client, 'POST', '/api/web/login', ['username' => $email, 'password' => 'password']);
    }
}

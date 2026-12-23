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
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use SymfonyCasts\Bundle\ResetPassword\ResetPasswordHelperInterface;
use Zenstruck\Foundry\Attribute\ResetDatabase;

#[ResetDatabase]
final class ResetPasswordApiTest extends WebTestCase
{
    use WebApiTestTrait;

    public function testAKnownAddressReceivesTheLink(): void
    {
        $client = self::createClient();
        UserFactory::createOne(['email' => 'ada@example.test']);

        $this->api($client, 'POST', '/api/web/reset-password/request', ['email' => 'ada@example.test']);

        self::assertResponseStatusCodeSame(202);
        self::assertEmailCount(1);
        self::assertEmailAddressContains(self::getMailerMessage(), 'to', 'ada@example.test');
    }

    public function testAnAddressAnAdministratorJustSetReceivesNoLinkForADay(): void
    {
        $client = self::createClient();
        UserFactory::createOne(['email' => 'ada@example.test', 'emailChangedByAdminAt' => new \DateTimeImmutable('-23 hours')]);
        UserFactory::createOne(['email' => 'grace@example.test', 'emailChangedByAdminAt' => new \DateTimeImmutable('-25 hours')]);

        $this->api($client, 'POST', '/api/web/reset-password/request', ['email' => 'ada@example.test']);
        self::assertResponseStatusCodeSame(202);
        self::assertEmailCount(0);

        $this->api($client, 'POST', '/api/web/reset-password/request', ['email' => 'grace@example.test']);
        self::assertResponseStatusCodeSame(202);
        self::assertEmailCount(1);
    }

    public function testAnUnknownAddressGetsTheSameAnswerAndNoMail(): void
    {
        $client = self::createClient();

        $this->api($client, 'POST', '/api/web/reset-password/request', ['email' => 'nobody@example.test']);

        self::assertResponseStatusCodeSame(202);
        self::assertEmailCount(0);
    }

    public function testAMalformedAddressIsRejected(): void
    {
        $client = self::createClient();

        $this->api($client, 'POST', '/api/web/reset-password/request', ['email' => 'nope']);

        self::assertResponseStatusCodeSame(422);
    }

    public function testResetSetsTheNewPasswordAndConsumesTheToken(): void
    {
        $client = self::createClient();
        $user = UserFactory::createOne(['email' => 'ada@example.test', 'password' => 'old-password']);
        $helper = self::getContainer()->get(ResetPasswordHelperInterface::class);
        $token = $helper->generateResetToken($user)->getToken();

        $this->api($client, 'POST', '/api/web/reset-password/reset', ['token' => $token, 'password' => 'brand-new-password']);
        self::assertResponseStatusCodeSame(204);
        self::assertEmailCount(1);
        self::assertEmailAddressContains(self::getMailerMessage(), 'to', 'ada@example.test');

        $this->api($client, 'POST', '/api/web/login', ['username' => 'ada@example.test', 'password' => 'brand-new-password']);
        self::assertResponseStatusCodeSame(200);
        self::assertNotNull(self::getContainer()->get(EntityManagerInterface::class)->find(User::class, $user->getId())->getPasswordChangedAt());

        $this->api($client, 'POST', '/api/web/reset-password/reset', ['token' => $token, 'password' => 'another-password']);
        self::assertResponseStatusCodeSame(422);
    }

    public function testAResetSignsOutEveryBrowser(): void
    {
        $client = self::createClient();
        $user = UserFactory::createOne(['email' => 'ada@example.test', 'password' => 'old-password']);
        $this->api($client, 'POST', '/api/web/login', ['username' => 'ada@example.test', 'password' => 'old-password', '_remember_me' => true]);
        $token = self::getContainer()->get(ResetPasswordHelperInterface::class)->generateResetToken($user)->getToken();

        $this->api($client, 'POST', '/api/web/reset-password/reset', ['token' => $token, 'password' => 'brand-new-password']);
        self::assertResponseStatusCodeSame(204);

        $this->api($client, 'GET', '/api/web/me');
        self::assertResponseStatusCodeSame(401);
    }

    public function testAnInvalidTokenIsRejected(): void
    {
        $client = self::createClient();

        $data = $this->api($client, 'POST', '/api/web/reset-password/reset', ['token' => 'garbage', 'password' => 'brand-new-password']);

        self::assertResponseStatusCodeSame(422);
        self::assertSame('token', $data['violations'][0]['propertyPath']);
        self::assertEmailCount(0);
    }

    public function testAShortPasswordIsRejected(): void
    {
        $client = self::createClient();

        $data = $this->api($client, 'POST', '/api/web/reset-password/reset', ['token' => 'whatever', 'password' => 'short']);

        self::assertResponseStatusCodeSame(422);
        self::assertSame('password', $data['violations'][0]['propertyPath']);
    }

    public function testRequestsBeyondTheLimitAreSilentlyDropped(): void
    {
        $client = self::createClient();
        UserFactory::createOne(['email' => 'ada@example.test']);

        for ($i = 0; $i < 5; ++$i) {
            $this->api($client, 'POST', '/api/web/reset-password/request', ['email' => 'nobody@example.test']);
        }
        $this->api($client, 'POST', '/api/web/reset-password/request', ['email' => 'ada@example.test']);

        self::assertResponseStatusCodeSame(202);
        self::assertEmailCount(0);
    }

    public function testResetAttemptsAreRateLimited(): void
    {
        $client = self::createClient();

        for ($i = 0; $i < 10; ++$i) {
            $this->api($client, 'POST', '/api/web/reset-password/reset', ['token' => 'garbage', 'password' => 'brand-new-password']);
            self::assertResponseStatusCodeSame(422);
        }

        $data = $this->api($client, 'POST', '/api/web/reset-password/reset', ['token' => 'garbage', 'password' => 'brand-new-password']);

        self::assertResponseStatusCodeSame(429);
        self::assertSame('too_many_requests', $data['code']);
    }
}

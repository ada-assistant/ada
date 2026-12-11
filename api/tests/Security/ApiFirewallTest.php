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
use App\Entity\UserDevice;
use App\Factory\UserFactory;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Zenstruck\Foundry\Attribute\ResetDatabase;

/**
 * The `api` firewall is stateless and never overlaps with `main` — a stolen device token must
 * never open the web app, and a stolen session cookie must never open /api/cli/*.
 */
#[ResetDatabase]
final class ApiFirewallTest extends WebTestCase
{
    public function testMeWithoutATokenIs401WithoutARedirectToLogin(): void
    {
        $client = self::createClient();

        $client->request('GET', '/api/cli/me');

        self::assertResponseStatusCodeSame(401);
    }

    public function testASessionCookieAloneDoesNotOpenTheApiFirewall(): void
    {
        $client = self::createClient();
        UserFactory::createOne(['email' => 'user@example.com', 'password' => 'correct-password']);

        // loginUser() seeds the token storage directly, ignoring firewall boundaries — a real login
        // puts a genuine session cookie in the browser, which the stateless `api` firewall must ignore
        $client->request('POST', '/api/web/login', content: json_encode(['username' => 'user@example.com', 'password' => 'correct-password']), server: [
            'HTTP_SEC_FETCH_SITE' => 'same-origin',
            'CONTENT_TYPE' => 'application/json',
        ]);
        self::assertResponseStatusCodeSame(200);

        $client->request('GET', '/api/cli/me');

        self::assertResponseStatusCodeSame(401);
    }

    public function testADeviceTokenDoesNotOpenTheWebApp(): void
    {
        $client = self::createClient();
        $user = UserFactory::createOne();
        $token = $this->createDevice($user);

        $client->request('GET', '/api/web/me', server: ['HTTP_AUTHORIZATION' => 'Bearer '.$token]);

        // no session behind the bearer token on the `main` firewall — treated as anonymous
        self::assertResponseStatusCodeSame(401);
    }

    public function testAValidDeviceTokenOpensMe(): void
    {
        $client = self::createClient();
        $user = UserFactory::createOne(['email' => 'device-owner@example.com']);
        $token = $this->createDevice($user);

        $client->request('GET', '/api/cli/me', server: ['HTTP_AUTHORIZATION' => 'Bearer '.$token]);

        self::assertResponseIsSuccessful();
        $data = json_decode((string) $client->getResponse()->getContent(), true, flags: \JSON_THROW_ON_ERROR);
        self::assertSame('device-owner@example.com', $data['user']['email']);
    }

    public function testARevokedDeviceTokenIsRejected(): void
    {
        $client = self::createClient();
        $user = UserFactory::createOne();
        $token = $this->createDevice($user, revoked: true);

        $client->request('GET', '/api/cli/me', server: ['HTTP_AUTHORIZATION' => 'Bearer '.$token]);

        self::assertResponseStatusCodeSame(401);
    }

    public function testABlockedUsersDeviceTokenIsRejected(): void
    {
        $client = self::createClient();
        $user = UserFactory::createOne(['isBlocked' => true]);
        $token = $this->createDevice($user);

        $client->request('GET', '/api/cli/me', server: ['HTTP_AUTHORIZATION' => 'Bearer '.$token]);

        self::assertResponseStatusCodeSame(401);
    }

    private function createDevice(User $user, bool $revoked = false): string
    {
        $token = 'ada_test-token-'.bin2hex(random_bytes(8));

        $device = (new UserDevice())
            ->setUser($user)
            ->setName('Test device')
            ->setSlug('test-device-'.bin2hex(random_bytes(4)))
            ->setPlatform('darwin-arm64')
            ->setTokenHash(hash('sha256', $token));

        if ($revoked) {
            $device->setRevokedAt(new \DateTimeImmutable());
        }

        $em = self::getContainer()->get(EntityManagerInterface::class);
        \assert($em instanceof EntityManagerInterface);
        $em->persist($device);
        $em->flush();

        return $token;
    }
}

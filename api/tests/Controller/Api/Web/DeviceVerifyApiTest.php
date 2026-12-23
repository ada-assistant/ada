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

use App\Entity\DeviceAuthorizationRequest;
use App\Entity\UserDevice;
use App\Enum\DeviceAuthorizationStatus;
use App\Factory\UserFactory;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Zenstruck\Foundry\Attribute\ResetDatabase;

#[ResetDatabase]
final class DeviceVerifyApiTest extends WebTestCase
{
    use ClockSensitiveTrait;
    use WebApiTestTrait;

    public function testItRequiresAuthentication(): void
    {
        $client = self::createClient();

        $this->api($client, 'POST', '/api/web/devices/verify', ['user_code' => 'WDJBMJHT']);

        self::assertResponseStatusCodeSame(401);
    }

    public function testASubmittedCodeShowsTheTerminalWaitingForApproval(): void
    {
        $client = self::createClient();
        $this->login($client);
        $request = $this->createPendingRequest('WDJBMJHT');

        $data = $this->api($client, 'POST', '/api/web/devices/verify', ['user_code' => 'wdjb-mjht']);

        self::assertResponseIsSuccessful();
        self::assertSame($request->getId(), $data['id']);
        self::assertSame('MacBook Pro', $data['device_name']);
        self::assertSame('darwin-arm64', $data['platform']);
        self::assertSame('203.0.113.10', $data['ip']);
        self::assertNotNull($data['expires_at']);
    }

    public function testAnUnknownOrExpiredCodeIsRefused(): void
    {
        $client = self::createClient();
        $this->login($client);
        $this->createPendingRequest('EXPIREDX', '-1 minute');

        $unknown = $this->api($client, 'POST', '/api/web/devices/verify', ['user_code' => 'NOPENOPE']);
        self::assertResponseStatusCodeSame(422);
        self::assertSame(['user_code'], array_column($unknown['violations'], 'propertyPath'));

        $this->api($client, 'POST', '/api/web/devices/verify', ['user_code' => 'EXPIREDX']);
        self::assertResponseStatusCodeSame(422);

        $this->api($client, 'POST', '/api/web/devices/verify', ['user_code' => ' ']);
        self::assertResponseStatusCodeSame(422);
    }

    public function testApprovingIssuesADeviceAndATokenTheCliCanCollect(): void
    {
        $client = self::createClient();
        $user = $this->login($client);
        $request = $this->createPendingRequest('WDJBMJHT');
        $deviceCode = 'device-code-'.bin2hex(random_bytes(8));
        $request->setDeviceCodeHash(hash('sha256', $deviceCode));
        $this->em()->flush();
        $id = $request->getId();

        $this->api($client, 'POST', '/api/web/devices/verify', ['user_code' => 'WDJBMJHT']);
        $device = $this->api($client, 'POST', \sprintf('/api/web/devices/verify/%d/approve', $id));

        self::assertResponseIsSuccessful();
        self::assertSame('MacBook Pro', $device['name']);
        self::assertSame('macbook-pro', $device['slug']);
        self::assertArrayNotHasKey('token', $device);
        self::assertEmailCount(1);
        self::assertEmailAddressContains(self::getMailerMessage(), 'to', (string) $user->getEmail());
        self::assertSame('security', $this->em()->getConnection()->fetchOne('SELECT kind FROM notification WHERE owner_id = ?', [$user->getId()]));
        $this->em()->clear();
        $stored = $this->em()->find(DeviceAuthorizationRequest::class, $id);
        self::assertSame(DeviceAuthorizationStatus::APPROVED, $stored->getStatus());
        self::assertSame($user->getId(), $stored->getApprovedBy()->getId());
        self::assertSame($device['id'], $stored->getIssuedDevice()->getId());
        self::assertStringStartsWith('ada_', (string) $stored->getIssuedToken());

        $this->api($client, 'POST', '/api/web/devices/verify/'.$id.'/approve');
        self::assertResponseStatusCodeSame(409);
        self::assertSame(1, $this->em()->getRepository(UserDevice::class)->count([]));
        self::assertSame(1, (int) self::getContainer()->get(Connection::class)->fetchOne("SELECT COUNT(*) FROM audit_event WHERE action = 'device.linked'"));
    }

    public function testApprovingAnIdNeverSubmittedInThisSessionIsRefused(): void
    {
        $client = self::createClient();
        $this->login($client);
        $id = $this->createPendingRequest('WDJBMJHT')->getId();

        $data = $this->api($client, 'POST', \sprintf('/api/web/devices/verify/%d/approve', $id));

        self::assertResponseStatusCodeSame(409);
        self::assertSame('unverified', $data['code']);
        self::assertSame(0, $this->em()->getRepository(UserDevice::class)->count([]));

        $data = $this->api($client, 'POST', \sprintf('/api/web/devices/verify/%d/deny', $id));
        self::assertResponseStatusCodeSame(409);
        self::assertSame('unverified', $data['code']);
        $this->em()->clear();
        self::assertSame(DeviceAuthorizationStatus::PENDING, $this->em()->find(DeviceAuthorizationRequest::class, $id)->getStatus());
    }

    public function testApprovingAnExpiredRequestIsRefused(): void
    {
        $client = self::createClient();
        $this->login($client);
        $id = $this->createPendingRequest('WDJBMJHT')->getId();
        $this->api($client, 'POST', '/api/web/devices/verify', ['user_code' => 'WDJBMJHT']);
        // the kernel rebooted after the request: reload the row through the current entity manager
        $this->em()->find(DeviceAuthorizationRequest::class, $id)->setExpiresAt(new \DateTimeImmutable('-1 minute'));
        $this->em()->flush();

        $data = $this->api($client, 'POST', \sprintf('/api/web/devices/verify/%d/approve', $id));

        self::assertResponseStatusCodeSame(409);
        self::assertSame('not_pending', $data['code']);
        self::assertSame(0, $this->em()->getRepository(UserDevice::class)->count([]));
    }

    public function testDenyingMarksTheRequestDenied(): void
    {
        $client = self::createClient();
        $this->login($client);
        $id = $this->createPendingRequest('WDJBMJHT')->getId();
        $this->api($client, 'POST', '/api/web/devices/verify', ['user_code' => 'WDJBMJHT']);

        $this->api($client, 'POST', \sprintf('/api/web/devices/verify/%d/deny', $id));

        self::assertResponseStatusCodeSame(204);
        $this->em()->clear();
        self::assertSame(DeviceAuthorizationStatus::DENIED, $this->em()->find(DeviceAuthorizationRequest::class, $id)->getStatus());
        self::assertSame(0, $this->em()->getRepository(UserDevice::class)->count([]));
        self::assertSame(1, (int) self::getContainer()->get(Connection::class)->fetchOne("SELECT COUNT(*) FROM audit_event WHERE action = 'device.denied'"));
    }

    public function testEveryStepNeedsAFreshLogin(): void
    {
        $client = self::createClient();
        $this->login($client);
        $id = $this->createPendingRequest('WDJBMJHT')->getId();
        $this->api($client, 'POST', '/api/web/devices/verify', ['user_code' => 'WDJBMJHT']);
        $this->ageLastInteractiveLogin(16 * 60);

        foreach ([
            ['/api/web/devices/verify', ['user_code' => 'WDJBMJHT']],
            [\sprintf('/api/web/devices/verify/%d/approve', $id), null],
            [\sprintf('/api/web/devices/verify/%d/deny', $id), null],
        ] as [$uri, $body]) {
            $data = $this->api($client, 'POST', $uri, $body);

            self::assertResponseStatusCodeSame(403);
            self::assertSame('reauth_required', $data['code']);
        }

        $this->em()->clear();
        self::assertSame(DeviceAuthorizationStatus::PENDING, $this->em()->find(DeviceAuthorizationRequest::class, $id)->getStatus());
    }

    public function testARememberMeSessionIsAskedToLogInAgainNotRejectedAsAnonymous(): void
    {
        $client = self::createClient();
        $this->login($client, remember: true);
        $client->getCookieJar()->expire($client->getContainer()->getParameter('session.storage.options')['name'] ?? 'MOCKSESSID');

        $data = $this->api($client, 'POST', '/api/web/devices/verify', ['user_code' => 'WDJBMJHT']);

        self::assertResponseStatusCodeSame(403);
        self::assertSame('reauth_required', $data['code']);
    }

    public function testSubmittingIsRateLimitedPerUser(): void
    {
        $client = self::createClient();
        $this->login($client);

        for ($i = 0; $i < 10; ++$i) {
            $this->api($client, 'POST', '/api/web/devices/verify', ['user_code' => 'NOPENOPE']);
            self::assertResponseStatusCodeSame(422);
        }

        $data = $this->api($client, 'POST', '/api/web/devices/verify', ['user_code' => 'NOPENOPE']);

        self::assertResponseStatusCodeSame(429);
        self::assertSame('too_many_requests', $data['code']);
    }

    // a real login, not loginUser(): only an interactive login records the proof the 15-minute gate reads
    private function login(KernelBrowser $client, bool $remember = false): \App\Entity\User
    {
        $user = UserFactory::createOne(['email' => 'user@example.com']);
        $this->api($client, 'POST', '/api/web/login', ['username' => 'user@example.com', 'password' => 'password', '_remember_me' => $remember]);
        self::assertResponseIsSuccessful();

        return $user;
    }

    private function ageLastInteractiveLogin(int $secondsAgo): void
    {
        self::mockTime(\sprintf('+%d seconds', $secondsAgo));
    }

    private function createPendingRequest(string $normalizedUserCode, string $expiresIn = '+10 minutes'): DeviceAuthorizationRequest
    {
        $request = (new DeviceAuthorizationRequest())
            ->setDeviceCodeHash(hash('sha256', bin2hex(random_bytes(16))))
            ->setUserCode($normalizedUserCode)
            ->setDeviceName('MacBook Pro')
            ->setPlatform('darwin-arm64')
            ->setRequestIp('203.0.113.10')
            ->setExpiresAt(new \DateTimeImmutable($expiresIn));

        $this->em()->persist($request);
        $this->em()->flush();

        return $request;
    }

    private function em(): EntityManagerInterface
    {
        return self::getContainer()->get(EntityManagerInterface::class);
    }
}

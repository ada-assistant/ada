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

namespace App\Tests\Controller\Api;

use App\Entity\DeviceAuthorizationRequest;
use App\Entity\UserDevice;
use App\Enum\DeviceAuthorizationStatus;
use App\Factory\UserFactory;
use App\Repository\DeviceAuthorizationRequestRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Zenstruck\Foundry\Attribute\ResetDatabase;

/**
 * RFC 8628 device authorization grant — POST /api/cli/device/{code,token}.
 */
#[ResetDatabase]
final class DeviceAuthorizationControllerTest extends WebTestCase
{
    // cache.rate_limiter is filesystem-backed on purpose (see rate_limiter.yaml): its reset() only flushes
    // deferred writes, which is what lets the device_code_poll slow_down assertions below span two real HTTP
    // calls. The framework clears it between tests (kernel.test_state), the fixed test-client IP never leaks.
    private function freshClient(): KernelBrowser
    {
        return self::createClient();
    }

    public function testCodeEndpointReturnsADeviceAndUserCode(): void
    {
        $client = $this->freshClient();

        $client->request('POST', '/api/cli/device/code', server: ['CONTENT_TYPE' => 'application/json'], content: json_encode([
            'device_name' => 'MacBook Pro',
            'platform' => 'darwin-arm64',
            'cli_version' => '1.0.0',
        ], \JSON_THROW_ON_ERROR));

        self::assertResponseIsSuccessful();
        $data = $this->decode($client);

        self::assertArrayHasKey('device_code', $data);
        self::assertMatchesRegularExpression('/^[A-Z]{4}-[A-Z]{4}$/', $data['user_code']);
        self::assertStringContainsString('/devices/verify', $data['verification_uri']);
        // verification_uri_complete carries the normalized (dash-free) code, the form the server
        // matches against — the dashed form in `user_code` above is display-only.
        self::assertStringContainsString(str_replace('-', '', (string) $data['user_code']), $data['verification_uri_complete']);
        self::assertSame(600, $data['expires_in']);
        self::assertSame(5, $data['interval']);
    }

    public function testCodeEndpointRejectsAMissingDeviceName(): void
    {
        $client = $this->freshClient();

        $client->request('POST', '/api/cli/device/code', server: ['CONTENT_TYPE' => 'application/json'], content: json_encode([
            'platform' => 'darwin-arm64',
        ], \JSON_THROW_ON_ERROR));

        self::assertResponseStatusCodeSame(422);
    }

    public function testCodeEndpointRateLimitsByIp(): void
    {
        $client = $this->freshClient();

        // config/packages/rate_limiter.yaml: device_code_request = 10 / 10 minutes per IP.
        for ($i = 0; $i < 10; ++$i) {
            $client->request('POST', '/api/cli/device/code', server: ['CONTENT_TYPE' => 'application/json'], content: json_encode([
                'device_name' => 'MacBook Pro',
                'platform' => 'darwin-arm64',
            ], \JSON_THROW_ON_ERROR));
            self::assertResponseIsSuccessful();
        }

        $client->request('POST', '/api/cli/device/code', server: ['CONTENT_TYPE' => 'application/json'], content: json_encode([
            'device_name' => 'MacBook Pro',
            'platform' => 'darwin-arm64',
        ], \JSON_THROW_ON_ERROR));

        self::assertResponseStatusCodeSame(429);
        self::assertSame('too_many_requests', $this->decode($client)['error']);
    }

    public function testTokenEndpointReturnsAuthorizationPendingForAPendingRequest(): void
    {
        $client = $this->freshClient();
        [$deviceCode] = $this->createRequest($client);

        $this->pollToken($client, $deviceCode);

        self::assertResponseStatusCodeSame(400);
        self::assertSame('authorization_pending', $this->decode($client)['error']);
    }

    public function testTokenEndpointReturnsExpiredTokenForAnUnknownDeviceCode(): void
    {
        $client = $this->freshClient();

        $this->pollToken($client, 'unknown-device-code');

        self::assertResponseStatusCodeSame(400);
        self::assertSame('expired_token', $this->decode($client)['error']);
    }

    public function testTokenEndpointReturnsExpiredTokenForAnExpiredRequest(): void
    {
        $client = $this->freshClient();
        [$deviceCode, $authorizationRequest] = $this->createRequest($client);

        $authorizationRequest->setExpiresAt((new \DateTimeImmutable())->modify('-1 second'));
        $this->em($client)->flush();

        $this->pollToken($client, $deviceCode);

        self::assertResponseStatusCodeSame(400);
        self::assertSame('expired_token', $this->decode($client)['error']);
    }

    /**
     * RFC 8628 §3.5: expired_token is tied to expires_in, not to "still pending". Without this,
     * an approved-but-never-polled request (the CLI crashed between approval and its own poll)
     * stayed redeemable for as long as the nightly purge hadn't yet caught up with it — up to 7
     * days instead of the 600s the device_code was ever supposed to live for.
     */
    public function testTokenEndpointReturnsExpiredTokenForAnApprovedButExpiredRequest(): void
    {
        $client = $this->freshClient();
        $user = UserFactory::createOne();
        [$deviceCode, $authorizationRequest] = $this->createRequest($client);

        $device = (new UserDevice())
            ->setUser($user)
            ->setName('MacBook Pro')
            ->setSlug('macbook-pro-expired')
            ->setPlatform('darwin-arm64')
            ->setTokenHash(hash('sha256', 'ada_test-token-expired'));

        $authorizationRequest
            ->setStatus(DeviceAuthorizationStatus::APPROVED)
            ->setIssuedDevice($device)
            ->setIssuedToken('ada_the-plaintext-token')
            ->setExpiresAt((new \DateTimeImmutable())->modify('-1 second'));

        $em = $this->em($client);
        $em->persist($device);
        $em->flush();

        $this->pollToken($client, $deviceCode);

        self::assertResponseStatusCodeSame(400);
        self::assertSame('expired_token', $this->decode($client)['error']);
    }

    public function testTokenEndpointReturnsAccessDeniedForADeniedRequest(): void
    {
        $client = $this->freshClient();
        [$deviceCode, $authorizationRequest] = $this->createRequest($client);

        $authorizationRequest->setStatus(DeviceAuthorizationStatus::DENIED);
        $this->em($client)->flush();

        $this->pollToken($client, $deviceCode);

        self::assertResponseStatusCodeSame(400);
        self::assertSame('access_denied', $this->decode($client)['error']);
    }

    public function testTokenEndpointReturnsSlowDownOnRapidPolling(): void
    {
        $client = $this->freshClient();
        [$deviceCode] = $this->createRequest($client);

        $this->pollToken($client, $deviceCode);
        self::assertSame('authorization_pending', $this->decode($client)['error']);

        $this->pollToken($client, $deviceCode);

        self::assertResponseStatusCodeSame(400);
        self::assertSame('slow_down', $this->decode($client)['error']);
    }

    /**
     * `/device/token` is unauthenticated — device_code_poll alone gives every distinct (bogus)
     * device_code its own fresh bucket, so without a per-IP limiter an anonymous caller could
     * issue unlimited requests overall. Each poll here uses a freshly-inserted, distinct code
     * (bypassing /device/code, itself rate-limited to 10/10min per IP) so device_code_poll's own
     * 1-per-5s-per-code slow_down never trips — isolating the IP limiter being tested.
     */
    public function testTokenEndpointRateLimitsByIp(): void
    {
        $client = $this->freshClient();
        $em = $this->em($client);

        // config/packages/rate_limiter.yaml: device_token_ip = 120 / minute per IP.
        for ($i = 0; $i < 120; ++$i) {
            $this->pollToken($client, $this->insertPendingRequest($em, 'ip-limit-code-'.$i));
            self::assertNotSame(429, $client->getResponse()->getStatusCode(), \sprintf('request #%d should not have been rate-limited yet', $i));
        }

        $this->pollToken($client, $this->insertPendingRequest($em, 'ip-limit-code-final'));

        self::assertResponseStatusCodeSame(429);
        self::assertSame('too_many_requests', $this->decode($client)['error']);
    }

    public function testTokenEndpointIssuesTheTokenExactlyOnce(): void
    {
        $client = $this->freshClient();
        $user = UserFactory::createOne();
        [$deviceCode, $authorizationRequest] = $this->createRequest($client);

        $device = (new UserDevice())
            ->setUser($user)
            ->setName('MacBook Pro')
            ->setSlug('macbook-pro')
            ->setPlatform('darwin-arm64')
            ->setTokenHash(hash('sha256', 'ada_test-token'));

        $authorizationRequest
            ->setStatus(DeviceAuthorizationStatus::APPROVED)
            ->setIssuedDevice($device)
            ->setIssuedToken('ada_the-plaintext-token');

        $em = $this->em($client);
        $em->persist($device);
        $em->flush();

        $this->pollToken($client, $deviceCode);

        self::assertResponseIsSuccessful();
        $data = $this->decode($client);
        self::assertSame('ada_the-plaintext-token', $data['access_token']);
        self::assertSame('Bearer', $data['token_type']);
        self::assertSame('macbook-pro', $data['device']['slug']);

        // second poll: the token was consumed, nothing left to hand out. Sleeps past the
        // device_code_poll slow_down window (5s) so this asserts CONSUMED, not slow_down.
        sleep(5);
        $this->pollToken($client, $deviceCode);

        self::assertResponseStatusCodeSame(400);
        self::assertSame('expired_token', $this->decode($client)['error']);

        $em->clear();
        $reloaded = $em->find(DeviceAuthorizationRequest::class, $authorizationRequest->getId());
        self::assertNotNull($reloaded);
        self::assertSame(DeviceAuthorizationStatus::CONSUMED, $reloaded->getStatus());
        self::assertNull($reloaded->getIssuedToken());
    }

    /**
     * @return array{0: string, 1: DeviceAuthorizationRequest} [deviceCode, entity]
     */
    private function createRequest(KernelBrowser $client): array
    {
        $client->request('POST', '/api/cli/device/code', server: ['CONTENT_TYPE' => 'application/json'], content: json_encode([
            'device_name' => 'MacBook Pro',
            'platform' => 'darwin-arm64',
        ], \JSON_THROW_ON_ERROR));

        $deviceCode = $this->decode($client)['device_code'];
        self::assertIsString($deviceCode);

        $repository = self::getContainer()->get(DeviceAuthorizationRequestRepository::class);
        $entity = $repository->findOneByDeviceCodeHash(hash('sha256', $deviceCode));
        self::assertNotNull($entity);

        return [$deviceCode, $entity];
    }

    // bypasses the rate-limited /device/code endpoint entirely — used only to generate many
    // distinct codes quickly for testTokenEndpointRateLimitsByIp, which must not itself trip
    // device_code_request's own 10/10min-per-IP limit on the way to exercising device_token_ip.
    private function insertPendingRequest(EntityManagerInterface $em, string $rawDeviceCode): string
    {
        $request = (new DeviceAuthorizationRequest())
            ->setDeviceCodeHash(hash('sha256', $rawDeviceCode))
            ->setUserCode(strtoupper(substr(hash('sha256', $rawDeviceCode), 0, 8)))
            ->setDeviceName('MacBook Pro')
            ->setPlatform('darwin-arm64')
            ->setExpiresAt((new \DateTimeImmutable())->modify('+600 seconds'));

        $em->persist($request);
        $em->flush();

        return $rawDeviceCode;
    }

    private function pollToken(KernelBrowser $client, string $deviceCode): void
    {
        $client->request('POST', '/api/cli/device/token', server: ['CONTENT_TYPE' => 'application/json'], content: json_encode([
            'grant_type' => 'urn:ietf:params:oauth:grant-type:device_code',
            'device_code' => $deviceCode,
        ], \JSON_THROW_ON_ERROR));
    }

    /**
     * @return array<string, mixed>
     */
    private function decode(KernelBrowser $client): array
    {
        $content = $client->getResponse()->getContent();
        self::assertIsString($content);

        return json_decode($content, true, flags: \JSON_THROW_ON_ERROR);
    }

    private function em(KernelBrowser $client): EntityManagerInterface
    {
        /* @var EntityManagerInterface */
        return self::getContainer()->get(EntityManagerInterface::class);
    }
}

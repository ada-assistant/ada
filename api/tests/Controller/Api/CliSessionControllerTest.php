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

use App\Entity\DeviceSession;
use App\Entity\User;
use App\Entity\UserDevice;
use App\Factory\UserFactory;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Zenstruck\Foundry\Attribute\ResetDatabase;

#[ResetDatabase]
final class CliSessionControllerTest extends WebTestCase
{
    public function testAnnounceStoresTheToolsSnapshotAndReturnsAMercureToken(): void
    {
        $client = self::createClient();
        $user = UserFactory::createOne();
        $token = $this->createDevice($user);

        $client->request('POST', '/api/cli/session', server: [
            'HTTP_AUTHORIZATION' => 'Bearer '.$token,
            'CONTENT_TYPE' => 'application/json',
        ], content: json_encode([
            'tools' => [
                ['name' => 'fs_read', 'title' => 'Read a file', 'description' => 'Reads a local file.', 'inputSchema' => ['type' => 'object'], 'annotations' => ['readOnlyHint' => true]],
            ],
            'cli_version' => '1.0.0',
            'platform' => 'darwin-arm64',
        ], \JSON_THROW_ON_ERROR));

        self::assertResponseIsSuccessful();
        $data = json_decode((string) $client->getResponse()->getContent(), true, flags: \JSON_THROW_ON_ERROR);
        self::assertSame(['mercure', 'device', 'server'], array_keys($data));
        self::assertSame(['hub_url', 'jwt', 'topics'], array_keys($data['mercure']));
        self::assertSame(['public_id', 'slug'], array_keys($data['device']));
        self::assertSame(['min_cli_version'], array_keys($data['server']));
        self::assertSame('darwin-arm64', $this->reloadDevice($token)->getPlatform());
        self::assertSame([
            ['name' => 'fs_read', 'title' => 'Read a file', 'description' => 'Reads a local file.', 'input_schema' => ['type' => 'object'], 'read_only' => true],
        ], $this->reloadDevice($token)->getToolsSnapshot());
    }

    public function testMeReturnsTheKeysTheCliParses(): void
    {
        $client = self::createClient();
        $token = $this->createDevice(UserFactory::createOne());

        $client->request('GET', '/api/cli/me', server: ['HTTP_AUTHORIZATION' => 'Bearer '.$token]);

        self::assertResponseIsSuccessful();
        $data = json_decode((string) $client->getResponse()->getContent(), true, flags: \JSON_THROW_ON_ERROR);
        self::assertSame(['user', 'device', 'server', 'usage'], array_keys($data));
        self::assertSame(['email', 'name'], array_keys($data['user']));
        self::assertSame(['public_id', 'slug', 'name', 'platform', 'trust'], array_keys($data['device']));
        self::assertSame(['version', 'min_cli_version', 'context_budget', 'uploads'], array_keys($data['server']));
        self::assertSame(128_000, $data['server']['context_budget']);
        self::assertSame(['input_used', 'input_quota', 'output_used', 'output_quota', 'is_exhausted', 'reset_date'], array_keys($data['usage']));
        self::assertSame(0, $data['usage']['input_used']);
    }

    public function testAnnounceRejectsAnOverlongToolName(): void
    {
        $client = self::createClient();
        $user = UserFactory::createOne();
        $token = $this->createDevice($user);

        // caught by CliSessionAnnounceRequest's own Length(max: 48) constraint now — a 422 from
        // request-payload validation, ahead of ever reaching McpSnapshotBuilder's own
        // "device_<slug>_<name>" <= 64 chars backstop (McpToolNaming::MAX_TOOL_NAME_LENGTH)
        $client->request('POST', '/api/cli/session', server: [
            'HTTP_AUTHORIZATION' => 'Bearer '.$token,
            'CONTENT_TYPE' => 'application/json',
        ], content: json_encode([
            'tools' => [
                ['name' => str_repeat('a', 60), 'title' => null, 'description' => null, 'inputSchema' => ['type' => 'object']],
            ],
            'cli_version' => '1.0.0',
            'platform' => 'darwin-arm64',
        ], \JSON_THROW_ON_ERROR));

        self::assertResponseStatusCodeSame(422);
    }

    public function testAnnounceRejectsAnEmptyToolName(): void
    {
        $client = self::createClient();
        $user = UserFactory::createOne();
        $token = $this->createDevice($user);

        $client->request('POST', '/api/cli/session', server: [
            'HTTP_AUTHORIZATION' => 'Bearer '.$token,
            'CONTENT_TYPE' => 'application/json',
        ], content: json_encode([
            'tools' => [
                ['name' => '', 'title' => null, 'description' => null, 'inputSchema' => ['type' => 'object']],
            ],
            'cli_version' => '1.0.0',
            'platform' => 'darwin-arm64',
        ], \JSON_THROW_ON_ERROR));

        self::assertResponseStatusCodeSame(422);
    }

    public function testAnnounceRejectsANonStringToolName(): void
    {
        $client = self::createClient();
        $user = UserFactory::createOne();
        $token = $this->createDevice($user);

        $client->request('POST', '/api/cli/session', server: [
            'HTTP_AUTHORIZATION' => 'Bearer '.$token,
            'CONTENT_TYPE' => 'application/json',
        ], content: json_encode([
            'tools' => [
                ['name' => [], 'title' => null, 'description' => null, 'inputSchema' => ['type' => 'object']],
            ],
            'cli_version' => '1.0.0',
            'platform' => 'darwin-arm64',
        ], \JSON_THROW_ON_ERROR));

        self::assertResponseStatusCodeSame(422);
    }

    public function testAnnounceRejectsMoreThanTheMaximumNumberOfTools(): void
    {
        $client = self::createClient();
        $user = UserFactory::createOne();
        $token = $this->createDevice($user);

        $tools = [];
        for ($i = 0; $i < 65; ++$i) {
            $tools[] = ['name' => 'tool_'.$i, 'title' => null, 'description' => null, 'inputSchema' => ['type' => 'object']];
        }

        $client->request('POST', '/api/cli/session', server: [
            'HTTP_AUTHORIZATION' => 'Bearer '.$token,
            'CONTENT_TYPE' => 'application/json',
        ], content: json_encode([
            'tools' => $tools,
            'cli_version' => '1.0.0',
            'platform' => 'darwin-arm64',
        ], \JSON_THROW_ON_ERROR));

        self::assertResponseStatusCodeSame(422);
    }

    public function testAnnounceRejectsAnOversizedInputSchema(): void
    {
        $client = self::createClient();
        $user = UserFactory::createOne();
        $token = $this->createDevice($user);

        $client->request('POST', '/api/cli/session', server: [
            'HTTP_AUTHORIZATION' => 'Bearer '.$token,
            'CONTENT_TYPE' => 'application/json',
        ], content: json_encode([
            'tools' => [
                ['name' => 'fs_read', 'title' => null, 'description' => null, 'inputSchema' => ['huge' => str_repeat('x', 20_000)]],
            ],
            'cli_version' => '1.0.0',
            'platform' => 'darwin-arm64',
        ], \JSON_THROW_ON_ERROR));

        self::assertResponseStatusCodeSame(422);
    }

    public function testAnnounceRateLimitsByDevice(): void
    {
        $client = self::createClient();
        $user = UserFactory::createOne();
        $token = $this->createDevice($user);
        $payload = json_encode([
            'tools' => [],
            'cli_version' => '1.0.0',
            'platform' => 'darwin-arm64',
        ], \JSON_THROW_ON_ERROR);

        // config/packages/rate_limiter.yaml: device_session = 20 / minute per device.
        for ($i = 0; $i < 20; ++$i) {
            $client->request('POST', '/api/cli/session', server: [
                'HTTP_AUTHORIZATION' => 'Bearer '.$token,
                'CONTENT_TYPE' => 'application/json',
            ], content: $payload);
            self::assertResponseIsSuccessful();
        }

        $client->request('POST', '/api/cli/session', server: [
            'HTTP_AUTHORIZATION' => 'Bearer '.$token,
            'CONTENT_TYPE' => 'application/json',
        ], content: $payload);

        self::assertResponseStatusCodeSame(429);
        self::assertSame('too_many_requests', json_decode((string) $client->getResponse()->getContent(), true, flags: \JSON_THROW_ON_ERROR)['code']);
    }

    public function testAnnounceRequiresADeviceToken(): void
    {
        $client = self::createClient();

        $client->request('POST', '/api/cli/session', server: ['CONTENT_TYPE' => 'application/json'], content: '{}');

        self::assertResponseStatusCodeSame(401);
    }

    public function testAnnounceWithASessionKeepsTheToolsOnTheSessionAndTheTopicPrivateToIt(): void
    {
        $client = self::createClient();
        $token = $this->createDevice(UserFactory::createOne());
        $sessionId = '0198f2e4-0000-7000-8000-000000000001';

        $data = $this->announce($client, $token, $sessionId, 'fs_read');

        self::assertSame(['mercure', 'device', 'server', 'session'], array_keys($data));
        self::assertSame(['id' => $sessionId], $data['session']);
        self::assertCount(1, $data['mercure']['topics']);
        self::assertStringEndsWith('/session/'.$sessionId, $data['mercure']['topics'][0]);
        self::assertNull($this->reloadDevice($token)->getToolsSnapshot(), 'the device-wide snapshot is cleared');
        $session = $this->findSession($token, $sessionId);
        self::assertSame('fs_read', $session->getToolsSnapshot()[0]['name'] ?? null);
    }

    public function testTwoSessionsKeepTwoSnapshotsAndReannouncingIsIdempotent(): void
    {
        $client = self::createClient();
        $token = $this->createDevice(UserFactory::createOne());
        $a = '0198f2e4-0000-7000-8000-00000000000a';
        $b = '0198f2e4-0000-7000-8000-00000000000b';

        $this->announce($client, $token, $a, 'fs_read');
        $this->announce($client, $token, $b, 'fs_list');
        $this->announce($client, $token, $a, 'fs_read');

        self::assertSame('fs_read', $this->findSession($token, $a)->getToolsSnapshot()[0]['name'] ?? null);
        self::assertSame('fs_list', $this->findSession($token, $b)->getToolsSnapshot()[0]['name'] ?? null);
        $em = self::getContainer()->get(EntityManagerInterface::class);
        \assert($em instanceof EntityManagerInterface);
        self::assertCount(2, $em->getRepository(DeviceSession::class)->findAll());
    }

    public function testAnnounceRejectsAnInvalidSessionHeader(): void
    {
        $client = self::createClient();
        $token = $this->createDevice(UserFactory::createOne());

        $this->announce($client, $token, 'not-a-uuid', 'fs_read');

        self::assertResponseStatusCodeSame(400);
    }

    public function testASeventeenthLiveSessionIsRefusedAndAStaleOneIsPurged(): void
    {
        $client = self::createClient();
        $token = $this->createDevice(UserFactory::createOne());
        for ($i = 1; $i <= 16; ++$i) {
            $this->announce($client, $token, \sprintf('0198f2e4-0000-7000-8000-%012d', $i), 'fs_read');
            self::assertResponseIsSuccessful();
        }

        $this->announce($client, $token, '0198f2e4-0000-7000-8000-000000000099', 'fs_read');
        self::assertResponseStatusCodeSame(429);

        $em = self::getContainer()->get(EntityManagerInterface::class);
        \assert($em instanceof EntityManagerInterface);
        $first = $this->findSession($token, '0198f2e4-0000-7000-8000-000000000001');
        $em->getConnection()->executeStatement('UPDATE device_session SET last_seen_at = :old WHERE id = :id', ['old' => '2000-01-01 00:00:00', 'id' => $first->getId()]);
        $em->clear();

        $this->announce($client, $token, '0198f2e4-0000-7000-8000-000000000099', 'fs_read');
        self::assertResponseIsSuccessful();
        self::assertNull($em->getRepository(DeviceSession::class)->findOneBy(['publicId' => \Symfony\Component\Uid\Uuid::fromString('0198f2e4-0000-7000-8000-000000000001')]));
    }

    public function testCloseMakesTheSessionDeadAtOnceAndIsIdempotent(): void
    {
        $client = self::createClient();
        $token = $this->createDevice(UserFactory::createOne());
        $id = '0198f2e4-0000-7000-8000-0000000000c1';
        $this->announce($client, $token, $id, 'fs_read');

        foreach ([1, 2] as $_) {
            $client->request('POST', '/api/cli/session/close', server: ['HTTP_AUTHORIZATION' => 'Bearer '.$token, 'HTTP_X_ADA_SESSION' => $id]);
            self::assertResponseStatusCodeSame(204);
        }
        $client->request('POST', '/api/cli/session/close', server: ['HTTP_AUTHORIZATION' => 'Bearer '.$token]);
        self::assertResponseStatusCodeSame(204);

        $session = $this->findSession($token, $id);
        self::assertFalse($session->isAlive(new \DateTimeImmutable(), 45));
    }

    /**
     * @return array<string, mixed>
     */
    private function announce(\Symfony\Bundle\FrameworkBundle\KernelBrowser $client, string $token, string $sessionId, string $tool): array
    {
        $client->request('POST', '/api/cli/session', server: [
            'HTTP_AUTHORIZATION' => 'Bearer '.$token,
            'HTTP_X_ADA_SESSION' => $sessionId,
            'CONTENT_TYPE' => 'application/json',
        ], content: json_encode([
            'tools' => [['name' => $tool, 'title' => null, 'description' => null, 'inputSchema' => ['type' => 'object'], 'annotations' => ['readOnlyHint' => true]]],
            'cli_version' => '1.0.0',
            'platform' => 'darwin-arm64',
        ], \JSON_THROW_ON_ERROR));

        $decoded = json_decode((string) $client->getResponse()->getContent(), true);

        return \is_array($decoded) ? $decoded : [];
    }

    private function findSession(string $token, string $sessionId): DeviceSession
    {
        $em = self::getContainer()->get(EntityManagerInterface::class);
        \assert($em instanceof EntityManagerInterface);
        $session = $em->getRepository(DeviceSession::class)->findOneBy(['publicId' => \Symfony\Component\Uid\Uuid::fromString($sessionId), 'device' => $this->reloadDevice($token)]);
        \assert($session instanceof DeviceSession);
        $em->refresh($session);

        return $session;
    }

    private function createDevice(User $user): string
    {
        $token = 'ada_test-token-'.bin2hex(random_bytes(8));

        $device = (new UserDevice())
            ->setUser($user)
            ->setName('Test device')
            ->setSlug('test-device-'.bin2hex(random_bytes(4)))
            ->setPlatform('darwin-arm64')
            ->setTokenHash(hash('sha256', $token));

        $em = self::getContainer()->get(EntityManagerInterface::class);
        \assert($em instanceof EntityManagerInterface);
        $em->persist($device);
        $em->flush();

        return $token;
    }

    private function reloadDevice(string $token): UserDevice
    {
        $em = self::getContainer()->get(EntityManagerInterface::class);
        \assert($em instanceof EntityManagerInterface);

        $device = $em->getRepository(UserDevice::class)->findOneBy(['tokenHash' => hash('sha256', $token)]);
        \assert($device instanceof UserDevice);

        $em->refresh($device);

        return $device;
    }
}

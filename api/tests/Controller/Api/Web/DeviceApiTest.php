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
use App\Entity\UserDevice;
use App\Enum\McpTrustLevel;
use App\Factory\UserFactory;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Zenstruck\Foundry\Attribute\ResetDatabase;

#[ResetDatabase]
final class DeviceApiTest extends WebTestCase
{
    use WebApiTestTrait;

    public function testItRequiresAuthentication(): void
    {
        $client = self::createClient();

        $this->api($client, 'GET', '/api/web/devices');

        self::assertResponseStatusCodeSame(401);
    }

    public function testTheListIsScopedToTheUserAndNeverCarriesTheTokenHash(): void
    {
        $client = self::createClient();
        $user = UserFactory::createOne();
        $client->loginUser($user);
        $mine = $this->createDevice($user, 'MacBook');
        $this->createDevice(UserFactory::createOne(), 'Not mine');

        $data = $this->api($client, 'GET', '/api/web/devices');
        $body = (string) $client->getResponse()->getContent();

        self::assertResponseIsSuccessful();
        self::assertSame(['MacBook'], array_column($data['devices'], 'name'));
        self::assertSame($mine->getPublicId()->toRfc4122(), $data['devices'][0]['public_id']);
        self::assertNull($data['devices'][0]['revoked_at']);
        self::assertStringNotContainsString($mine->getTokenHash(), $body);
        self::assertStringNotContainsString('token', $body);
    }

    public function testADeviceNeverSeenIsListedAfterTheOnesThatWere(): void
    {
        $client = self::createClient();
        $user = UserFactory::createOne();
        $client->loginUser($user);
        $this->createDevice($user, 'Never seen');
        $seen = $this->createDevice($user, 'Seen yesterday')->setLastSeenAt(new \DateTimeImmutable('-1 day'));
        $recent = $this->createDevice($user, 'Seen today')->setLastSeenAt(new \DateTimeImmutable('-1 hour'));
        self::getContainer()->get(EntityManagerInterface::class)->flush();

        $data = $this->api($client, 'GET', '/api/web/devices');

        self::assertSame([$recent->getName(), $seen->getName(), 'Never seen'], array_column($data['devices'], 'name'));
    }

    public function testADeviceIsRenamedAndAnEmptyNameIsRefused(): void
    {
        $client = self::createClient();
        $user = UserFactory::createOne();
        $client->loginUser($user);
        $device = $this->createDevice($user, 'MacBook');

        $data = $this->api($client, 'PATCH', '/api/web/devices/'.$device->getId(), ['name' => ' Work laptop ']);
        self::assertResponseIsSuccessful();
        self::assertSame('Work laptop', $data['name']);

        $data = $this->api($client, 'PATCH', '/api/web/devices/'.$device->getId(), ['name' => ' ']);
        self::assertResponseStatusCodeSame(422);
        self::assertSame(['name'], array_column($data['violations'], 'propertyPath'));
    }

    public function testRevokingStampsTheDeviceOnceAndKeepsItListed(): void
    {
        $client = self::createClient();
        $user = UserFactory::createOne();
        $client->loginUser($user);
        $device = $this->createDevice($user);

        $first = $this->api($client, 'POST', '/api/web/devices/'.$device->getId().'/revoke');
        self::assertResponseIsSuccessful();
        self::assertNotNull($first['revoked_at']);

        $second = $this->api($client, 'POST', '/api/web/devices/'.$device->getId().'/revoke');
        self::assertSame($first['revoked_at'], $second['revoked_at']);
        self::assertTrue($device->isRevoked());
        self::assertCount(1, $this->api($client, 'GET', '/api/web/devices')['devices']);
    }

    public function testADeviceIsDeleted(): void
    {
        $client = self::createClient();
        $user = UserFactory::createOne();
        $client->loginUser($user);
        $id = $this->createDevice($user)->getId();

        $this->api($client, 'DELETE', '/api/web/devices/'.$id);

        self::assertResponseStatusCodeSame(204);
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $em->clear();
        self::assertNull($em->find(UserDevice::class, $id));
    }

    #[DataProvider('foreignAccessCases')]
    public function testAnotherUsersDeviceIsForbidden(string $method, string $suffix): void
    {
        $client = self::createClient();
        $client->loginUser(UserFactory::createOne());
        $device = $this->createDevice(UserFactory::createOne());

        $this->api($client, $method, '/api/web/devices/'.$device->getId().$suffix, 'PATCH' === $method ? ['name' => 'x'] : null);

        self::assertResponseStatusCodeSame(403);
        self::assertFalse($device->isRevoked());
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function foreignAccessCases(): iterable
    {
        yield 'rename' => ['PATCH', ''];
        yield 'revoke' => ['POST', '/revoke'];
        yield 'delete' => ['DELETE', ''];
    }

    public function testNarrowingASettingNeedsNoFreshLoginAndTheListShowsIt(): void
    {
        $client = self::createClient();
        $user = UserFactory::createOne();
        $client->loginUser($user);
        $device = $this->createDevice($user);
        $listed = $this->api($client, 'GET', '/api/web/devices');
        self::assertSame('read_only', $listed['devices'][0]['trust']);
        self::assertFalse($listed['devices'][0]['allow_public_tiers']);

        $data = $this->api($client, 'PATCH', '/api/web/devices/'.$device->getId().'/settings', ['trust' => 'always_ask']);

        self::assertResponseIsSuccessful();
        self::assertSame('always_ask', $data['trust']);
        self::assertSame(McpTrustLevel::ALWAYS_ASK, $this->reload($device)->getTrust());
    }

    public function testWideningASettingNeedsAFreshLogin(): void
    {
        $client = self::createClient();
        $user = UserFactory::createOne();
        $client->loginUser($user);
        $device = $this->createDevice($user);

        $data = $this->api($client, 'PATCH', '/api/web/devices/'.$device->getId().'/settings', ['allow_public_tiers' => true]);

        self::assertResponseStatusCodeSame(403);
        self::assertSame('reauth_required', $data['code']);
        self::assertFalse($this->reload($device)->isAllowPublicTiers());
    }

    public function testWideningWorksAfterAnInteractiveLogin(): void
    {
        $client = self::createClient();
        $user = UserFactory::createOne(['email' => 'owner@example.com']);
        $this->api($client, 'POST', '/api/web/login', ['username' => 'owner@example.com', 'password' => 'password']);
        self::assertResponseIsSuccessful();
        $device = $this->createDevice($user);
        $this->reload($device)->setTrust(McpTrustLevel::ALWAYS_ASK);
        self::getContainer()->get(EntityManagerInterface::class)->flush();

        $data = $this->api($client, 'PATCH', '/api/web/devices/'.$device->getId().'/settings', ['trust' => 'read_only', 'allow_public_tiers' => true]);

        self::assertResponseIsSuccessful();
        self::assertSame('read_only', $data['trust']);
        self::assertTrue($data['allow_public_tiers']);
    }

    public function testFullTrustAndAnEmptyPayloadAreRefused(): void
    {
        $client = self::createClient();
        $user = UserFactory::createOne();
        $client->loginUser($user);
        $device = $this->createDevice($user);
        $url = '/api/web/devices/'.$device->getId().'/settings';

        $this->api($client, 'PATCH', $url, ['trust' => 'full']);
        self::assertResponseStatusCodeSame(422);

        $this->api($client, 'PATCH', $url, []);
        self::assertResponseStatusCodeSame(422);
        self::assertSame(McpTrustLevel::READ_ONLY, $this->reload($device)->getTrust());
    }

    public function testAnotherUsersDeviceCannotBeConfigured(): void
    {
        $client = self::createClient();
        $client->loginUser(UserFactory::createOne());
        $theirs = $this->createDevice(UserFactory::createOne());

        $this->api($client, 'PATCH', '/api/web/devices/'.$theirs->getId().'/settings', ['trust' => 'always_ask']);

        self::assertResponseStatusCodeSame(403);
    }

    private function reload(UserDevice $device): UserDevice
    {
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $em->clear();

        return $em->find(UserDevice::class, $device->getId()) ?? throw new \LogicException('Device vanished.');
    }

    private function createDevice(User $user, string $name = 'MacBook Pro'): UserDevice
    {
        $token = 'ada_'.bin2hex(random_bytes(16));
        $device = (new UserDevice())
            ->setUser($user)
            ->setName($name)
            ->setSlug('device-'.bin2hex(random_bytes(4)))
            ->setPlatform('darwin-arm64')
            ->setTokenHash(hash('sha256', $token));

        $em = self::getContainer()->get(EntityManagerInterface::class);
        $em->persist($device);
        $em->flush();

        return $device;
    }
}

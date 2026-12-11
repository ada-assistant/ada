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
use Symfony\Component\Uid\Uuid;
use Zenstruck\Foundry\Attribute\ResetDatabase;

#[ResetDatabase]
final class DeviceHeartbeatControllerTest extends WebTestCase
{
    public function testHeartbeatUpdatesLastSeenAtWithoutTheOneMinuteThrottle(): void
    {
        $client = self::createClient();
        $user = UserFactory::createOne();
        $token = $this->createDevice($user);

        $em = self::getContainer()->get(EntityManagerInterface::class);
        \assert($em instanceof EntityManagerInterface);
        $device = $em->getRepository(UserDevice::class)->findOneBy(['tokenHash' => hash('sha256', $token)]);
        \assert($device instanceof UserDevice);
        $device->setLastSeenAt(new \DateTimeImmutable('-30 seconds'));
        $em->flush();

        $client->request('POST', '/api/cli/heartbeat', server: ['HTTP_AUTHORIZATION' => 'Bearer '.$token]);

        self::assertResponseStatusCodeSame(204);

        $em->refresh($device);
        // DeviceLoginListener's own opportunistic write is throttled to once a minute — the
        // heartbeat endpoint must bypass that and always write
        self::assertGreaterThan(new \DateTimeImmutable('-5 seconds'), $device->getLastSeenAt());
    }

    public function testHeartbeatTouchesTheSessionItNames(): void
    {
        $client = self::createClient();
        $token = $this->createDevice(UserFactory::createOne());
        $em = self::getContainer()->get(EntityManagerInterface::class);
        \assert($em instanceof EntityManagerInterface);
        $device = $em->getRepository(UserDevice::class)->findOneBy(['tokenHash' => hash('sha256', $token)]);
        \assert($device instanceof UserDevice);
        $session = new DeviceSession($device, Uuid::v7(), new \DateTimeImmutable('-1 hour'));
        $em->persist($session);
        $em->flush();

        $client->request('POST', '/api/cli/heartbeat', server: ['HTTP_AUTHORIZATION' => 'Bearer '.$token, 'HTTP_X_ADA_SESSION' => (string) $session->getPublicId()]);

        self::assertResponseStatusCodeSame(204);
        $em->refresh($session);
        self::assertGreaterThan(new \DateTimeImmutable('-5 seconds'), $session->getLastSeenAt());
    }

    public function testHeartbeatOfAnUnknownSessionAsksToAnnounceAgain(): void
    {
        $client = self::createClient();
        $token = $this->createDevice(UserFactory::createOne());

        $client->request('POST', '/api/cli/heartbeat', server: ['HTTP_AUTHORIZATION' => 'Bearer '.$token, 'HTTP_X_ADA_SESSION' => (string) Uuid::v7()]);

        self::assertResponseStatusCodeSame(409);
        self::assertStringContainsString('unknown_session', (string) $client->getResponse()->getContent());
    }

    public function testFiveSessionsDoNotThrottleEachOther(): void
    {
        $client = self::createClient();
        $token = $this->createDevice(UserFactory::createOne());
        $em = self::getContainer()->get(EntityManagerInterface::class);
        \assert($em instanceof EntityManagerInterface);
        $device = $em->getRepository(UserDevice::class)->findOneBy(['tokenHash' => hash('sha256', $token)]);
        \assert($device instanceof UserDevice);
        $sessions = [];
        for ($i = 0; $i < 5; ++$i) {
            $sessions[] = $session = new DeviceSession($device, Uuid::v7());
            $em->persist($session);
        }
        $em->flush();

        foreach ($sessions as $session) {
            for ($beat = 0; $beat < 3; ++$beat) {
                $client->request('POST', '/api/cli/heartbeat', server: ['HTTP_AUTHORIZATION' => 'Bearer '.$token, 'HTTP_X_ADA_SESSION' => (string) $session->getPublicId()]);
                self::assertResponseStatusCodeSame(204);
            }
        }
    }

    public function testHeartbeatRequiresADeviceToken(): void
    {
        $client = self::createClient();

        $client->request('POST', '/api/cli/heartbeat');

        self::assertResponseStatusCodeSame(401);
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
}

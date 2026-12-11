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
use App\Repository\UserDeviceRepository;
use App\Security\DeviceTokenHandler;
use App\Tests\Double\RecordingLogger;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Security\Core\Exception\BadCredentialsException;

final class DeviceTokenHandlerTest extends TestCase
{
    public function testRejectsATokenWithoutTheAdaPrefix(): void
    {
        $devices = $this->createMock(UserDeviceRepository::class);
        $devices->expects(self::never())->method('findOneByTokenHash');

        $handler = new DeviceTokenHandler($devices);

        $this->expectException(BadCredentialsException::class);
        $handler->getUserBadgeFrom('not-ada-prefixed');
    }

    public function testARefusedTokenIsLoggedWithoutTheTokenItself(): void
    {
        $devices = $this->createStub(UserDeviceRepository::class);
        $devices->method('findOneByTokenHash')->willReturn(null);
        $logger = new RecordingLogger();

        try {
            (new DeviceTokenHandler($devices, new MockClock(), $logger))->getUserBadgeFrom('ada_super-secret-token');
        } catch (BadCredentialsException) {
        }

        self::assertSame('unknown', $logger->records[0]['context']['reason']);
        self::assertStringNotContainsString('super-secret-token', $logger->dump());
    }

    public function testRejectsAnUnknownToken(): void
    {
        $devices = $this->createStub(UserDeviceRepository::class);
        $devices->method('findOneByTokenHash')->willReturn(null);

        $handler = new DeviceTokenHandler($devices);

        $this->expectException(BadCredentialsException::class);
        $handler->getUserBadgeFrom('ada_unknown');
    }

    public function testRejectsARevokedDevice(): void
    {
        $device = $this->device();
        $device->setRevokedAt(new \DateTimeImmutable());

        $devices = $this->createStub(UserDeviceRepository::class);
        $devices->method('findOneByTokenHash')->willReturn($device);

        $handler = new DeviceTokenHandler($devices);

        $this->expectException(BadCredentialsException::class);
        $handler->getUserBadgeFrom('ada_valid');
    }

    public function testRejectsATokenUnusedForMoreThan90Days(): void
    {
        $device = $this->device();
        $device->setLastSeenAt(new \DateTimeImmutable('-91 days'));

        $devices = $this->createStub(UserDeviceRepository::class);
        $devices->method('findOneByTokenHash')->willReturn($device);

        $handler = new DeviceTokenHandler($devices, new MockClock());

        $this->expectException(BadCredentialsException::class);
        $handler->getUserBadgeFrom('ada_valid');
    }

    public function testAcceptsATokenSeenWithinTheLast90Days(): void
    {
        $device = $this->device();
        $device->setLastSeenAt(new \DateTimeImmutable('-1 day'));

        $devices = $this->createStub(UserDeviceRepository::class);
        $devices->method('findOneByTokenHash')->willReturn($device);

        $handler = new DeviceTokenHandler($devices, new MockClock());

        $badge = $handler->getUserBadgeFrom('ada_valid');

        self::assertSame('user@example.com', $badge->getUserIdentifier());
        self::assertSame(['device_id' => 42], $badge->getAttributes());
    }

    private function device(): UserDevice
    {
        $user = (new User())->setEmail('user@example.com');

        $device = new UserDevice();
        $device->setUser($user)
            ->setName('MacBook Pro')
            ->setSlug('macbook-pro')
            ->setPlatform('darwin-arm64')
            ->setTokenHash(hash('sha256', 'ada_valid'));

        $reflection = new \ReflectionProperty(UserDevice::class, 'id');
        $reflection->setValue($device, 42);

        return $device;
    }
}

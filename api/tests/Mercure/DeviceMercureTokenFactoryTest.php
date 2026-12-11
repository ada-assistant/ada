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

namespace App\Tests\Mercure;

use App\Entity\DeviceSession;
use App\Entity\User;
use App\Entity\UserDevice;
use App\Mercure\DeviceMercureTokenFactory;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Mercure\HubInterface;
use Symfony\Component\Mercure\Jwt\LcobucciFactory;
use Symfony\Component\Mercure\Jwt\TokenFactoryInterface;
use Symfony\Component\Uid\Uuid;

final class DeviceMercureTokenFactoryTest extends TestCase
{
    public function testWithoutASessionTheTokenKeepsTheDeviceTopic(): void
    {
        [$factory, $device] = $this->fixture();

        $topics = $factory->forSession($device)->topics;

        self::assertSame([\sprintf('user/7/device/%s', $device->getPublicId())], $topics);
    }

    public function testASessionTokenNeverCarriesTheDeviceTopicNorAnotherSessions(): void
    {
        [$factory, $device] = $this->fixture();
        $mine = new DeviceSession($device, Uuid::v7());
        $other = new DeviceSession($device, Uuid::v7());

        $subscription = $factory->forConversation($device, 12, $mine);
        $topics = $subscription->topics;
        $claims = json_decode((string) base64_decode(strtr(explode('.', $subscription->jwt)[1], '-_', '+/'), true), true);
        self::assertSame($topics, array_column($claims['authorization_details'][0]['topics'], 'match'));

        self::assertSame([
            \sprintf('user/7/device/%s/session/%s', $device->getPublicId(), $mine->getPublicId()),
            'user/7/conversation/12/events',
        ], $topics);
        self::assertNotContains($factory->deviceTopic($device), $topics);
        self::assertNotContains($factory->deviceTopic($device, $other), $topics);
    }

    /**
     * @return array{DeviceMercureTokenFactory, UserDevice}
     */
    private function fixture(): array
    {
        $user = new User();
        (new \ReflectionProperty(User::class, 'id'))->setValue($user, 7);
        $device = (new UserDevice())->setUser($user);

        $hub = $this->createStub(HubInterface::class);
        $real = new LcobucciFactory(str_repeat('k', 32));
        $hub->method('getFactory')->willReturn(new class($real) implements TokenFactoryInterface {
            public function __construct(private readonly LcobucciFactory $inner)
            {
            }

            public function create(array $grants = [], array $additionalClaims = []): string
            {
                return $this->inner->create($grants, $additionalClaims + ['iss' => 'ada', 'sub' => 'ada', 'client_id' => 'ada', 'aud' => 'ada']);
            }
        });

        return [new DeviceMercureTokenFactory($hub), $device];
    }
}

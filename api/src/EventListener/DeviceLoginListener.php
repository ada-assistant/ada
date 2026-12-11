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

namespace App\EventListener;

use App\Cli\CurrentDevice;
use App\Repository\UserDeviceRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Clock\NativeClock;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\Security\Http\Authenticator\Passport\Badge\UserBadge;
use Symfony\Component\Security\Http\Event\LoginSuccessEvent;

// fires on every authenticated request to /api/cli/* (the api firewall's access_token check
// dispatches LoginSuccessEvent per request, being stateless): resolves the device DeviceTokenHandler
// authenticated and posts it in CurrentDevice for controllers to read.
#[AsEventListener]
final readonly class DeviceLoginListener
{
    public function __construct(
        private CurrentDevice $currentDevice,
        private UserDeviceRepository $devices,
        private EntityManagerInterface $em,
        private ClockInterface $clock = new NativeClock(),
    ) {
    }

    public function __invoke(LoginSuccessEvent $event): void
    {
        if ('api' !== $event->getFirewallName()) {
            return;
        }

        $badge = $event->getPassport()->getBadge(UserBadge::class);
        $deviceId = $badge?->getAttributes()['device_id'] ?? null;
        if (!\is_int($deviceId)) {
            return;
        }

        $device = $this->devices->find($deviceId);
        if (null === $device) {
            return;
        }

        $this->currentDevice->set($device);
        $this->currentDevice->setSessionHeader($event->getRequest()->headers->get('X-Ada-Session'));

        // throttled to at most one write per minute — every /api/cli/* call would otherwise flush
        $now = $this->clock->now();
        $lastSeenAt = $device->getLastSeenAt();
        if (null === $lastSeenAt || $lastSeenAt < $now->modify('-1 minute')) {
            $device->setLastSeenAt($now)->setLastIp($event->getRequest()->getClientIp());
            $this->em->flush();
        }
    }
}

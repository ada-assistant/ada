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

namespace App\Cli;

use App\Entity\Conversation;
use App\Entity\UserDevice;
use App\Repository\ConversationRepository;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

final readonly class DeviceConversationGuard
{
    public function __construct(
        private CurrentDevice $currentDevice,
        private AuthorizationCheckerInterface $authorizationChecker,
        private ConversationRepository $conversations,
        private ClockInterface $clock,
        #[Autowire('%env(int:ada:ADA_DEVICE_ONLINE_GRACE)%')]
        private int $onlineGrace = 45,
    ) {
    }

    /**
     * The tools of a turn run in the terminal that submitted it: whoever writes to the conversation
     * (a message, an approval) takes the binding, and an older CLI, which sends no session, releases
     * it. Call it before the turn is dispatched.
     */
    public function bindToCurrentSession(Conversation $conversation): void
    {
        $session = $this->currentDevice->requireSessionIfSent();
        $bound = $conversation->getDeviceSession();
        if ($bound?->getId() === $session?->getId()) {
            return;
        }

        $this->conversations->persistDeviceSession($conversation, $session);
    }

    // another live terminal holds the tools: a hint for the user, never a lock
    public function isOpenElsewhere(Conversation $conversation): bool
    {
        $bound = $conversation->getDeviceSession();
        if (null === $bound) {
            return false;
        }

        return $bound->getId() !== $this->currentDevice->session()?->getId() && $bound->isAlive($this->clock->now(), $this->onlineGrace);
    }

    public function requireOwn(Conversation $conversation): UserDevice
    {
        // the device link alone has no IDOR today (a UserDevice belongs to exactly one user, and
        // $device->getUser() is that same authenticated user) — but this is the actual ownership
        // boundary, checked directly rather than only through the device relationship a future
        // code path (an admin tool, a re-link) could set on someone else's conversation.
        if (!$this->authorizationChecker->isGranted('OWNER', $conversation)) {
            throw new AccessDeniedException();
        }

        $device = $this->currentDevice->requireDevice();
        if ($conversation->getDevice()?->getId() !== $device->getId()) {
            throw new AccessDeniedException('This conversation is not linked to the current device.');
        }

        return $device;
    }
}

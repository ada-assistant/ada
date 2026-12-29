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

namespace App\Mercure;

use App\Entity\DeviceSession;
use App\Entity\UserDevice;
use Symfony\Component\Mercure\HubInterface;
use Symfony\Component\Mercure\Jwt\Grant;

/**
 * Mints the subscriber JWT a CLI device presents to the Mercure hub — 12h lifetime (the hub has no
 * revocation, so a short lifetime stands in for it; the CLI simply calls `POST /api/cli/session`
 * again to renew). Two shapes: a session-only token (just opened, no conversation yet) and a
 * conversation-scoped one (minted again by `POST /api/cli/conversations` and
 * `GET /api/cli/conversations/{uuid}`, since the conversation id cannot be known any earlier).
 */
final readonly class DeviceMercureTokenFactory
{
    private const string LIFETIME = '+12 hours';

    public function __construct(private HubInterface $hub)
    {
    }

    // with a session the token carries that session's topic and never the device's: a process only ever
    // hears the calls addressed to itself
    public function forSession(UserDevice $device, ?DeviceSession $session = null): MercureSubscription
    {
        return $this->mint([$this->deviceTopic($device, $session)]);
    }

    public function forConversation(UserDevice $device, int $conversationId, ?DeviceSession $session = null): MercureSubscription
    {
        return $this->mint([
            $this->deviceTopic($device, $session),
            // a terminal's own topic: the browser's subscription covers `…/conversation/…` only
            ConversationEventPublisher::terminalTopic($this->userId($device), $conversationId),
        ]);
    }

    /**
     * @param list<string> $subscribe
     */
    private function mint(array $subscribe): MercureSubscription
    {
        $factory = $this->hub->getFactory();

        // no hub configured (dev without Mercure, or the test double) — degrade like the rest of
        // the app already does rather than fail a request that has nothing to do with Mercure
        $jwt = $factory?->create([new Grant([Grant::ACTION_SUBSCRIBE], $subscribe)], ['exp' => new \DateTimeImmutable(self::LIFETIME)]) ?? '';

        return new MercureSubscription($jwt, $subscribe);
    }

    public function deviceTopic(UserDevice $device, ?DeviceSession $session = null): string
    {
        $topic = \sprintf('user/%d/device/%s', $this->userId($device), $device->getPublicId());

        return null === $session ? $topic : \sprintf('%s/session/%s', $topic, $session->getPublicId());
    }

    private function userId(UserDevice $device): int
    {
        $userId = $device->getUser()?->getId();
        \assert(null !== $userId);

        return $userId;
    }
}

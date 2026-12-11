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

namespace App\Mcp\Transport;

use App\Entity\DeviceSession;
use App\Entity\UserDevice;
use Psr\Log\LoggerInterface;
use Symfony\Component\Mercure\HubInterface;
use Symfony\Component\Mercure\Update;

/**
 * The single point App\Mcp\Transport\ReverseTransport::send() publishes a JSON-RPC message
 * through.
 * Topic is `user/{userId}/device/{publicId}` — cloisonné by user like every other Mercure topic in
 * this app, subscribed to by the CLI's own JWT minted at
 * `POST /api/cli/session`.
 */
final readonly class DeviceRpcPublisher
{
    public function __construct(private HubInterface $hub, private ?LoggerInterface $logger = null)
    {
    }

    public function publish(UserDevice $device, string $json, ?DeviceSession $session = null): void
    {
        $userId = $device->getUser()?->getId();
        \assert(null !== $userId);

        $topic = \sprintf('user/%d/device/%s', $userId, $device->getPublicId());
        if (null !== $session) {
            $topic .= '/session/'.$session->getPublicId();
        }

        try {
            $this->hub->publish(new Update($topic, $json, true));
        } catch (\Throwable $e) {
            $this->logger?->error('The Mercure hub refused a device RPC message.', ['device_id' => $device->getId(), 'owner_id' => $userId, 'exception' => $e]);

            throw $e;
        }
    }
}

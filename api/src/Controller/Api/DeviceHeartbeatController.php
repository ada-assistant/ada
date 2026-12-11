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

namespace App\Controller\Api;

use App\Api\RateLimitGuard;
use App\Api\Resource\ProblemResource;
use App\Cli\CurrentDevice;
use Doctrine\ORM\EntityManagerInterface;
use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\Routing\Attribute\Route;

/**
 * `POST /api/cli/heartbeat`, called every ~20s while the CLI is connected. Writes lastSeenAt
 * unconditionally, unlike App\EventListener\DeviceLoginListener's own opportunistic write (fired on
 * every /api/cli/* request but throttled to once a minute) — the heartbeat is the one signal that
 * fires at a controlled cadence even when nothing else is happening, and App\Mcp\McpCatalog's
 * device gating (UserDevice::isAvailable(), advanced.device.online_grace) needs it fresh, not up
 * to a minute stale.
 */
#[Route('/api/cli/heartbeat', name: 'api_cli_heartbeat', methods: ['POST'])]
final class DeviceHeartbeatController extends AbstractController
{
    public function __construct(
        private readonly CurrentDevice $currentDevice,
        private readonly EntityManagerInterface $em,
        private readonly RateLimitGuard $rateLimit,
        #[Autowire(service: 'limiter.device_heartbeat')]
        private readonly RateLimiterFactory $limiter,
    ) {
    }

    #[OA\Parameter(name: 'X-Ada-Session', in: 'header', required: false, description: 'The process heartbeating', schema: new OA\Schema(type: 'string', format: 'uuid'))]
    #[OA\Response(response: 426, description: '`upgrade_required`: the CLI is older than ADA_CLI_MIN_VERSION', content: new OA\JsonContent(ref: new Model(type: ProblemResource::class)))]
    #[OA\Response(response: 204, description: 'The device (and the session, when sent) is marked online')]
    #[OA\Response(response: 409, description: '`unknown_session`: the session was purged, announce it again', content: new OA\JsonContent(ref: new Model(type: ProblemResource::class)))]
    #[OA\Response(response: 429, description: 'Too many heartbeats', content: new OA\JsonContent(ref: new Model(type: ProblemResource::class)))]
    public function __invoke(Request $request): void
    {
        $device = $this->currentDevice->requireDevice();

        $session = $this->currentDevice->requireSessionIfSent();
        $this->rateLimit->consume($this->limiter, $this->currentDevice->limiterKey());

        $now = new \DateTimeImmutable();
        $session?->touch($now);
        $device->setLastSeenAt($now);
        $device->setLastIp($request->getClientIp());
        $this->em->flush();
    }
}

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

use App\Api\Problem\ApiProblemException;
use App\Api\RateLimitGuard;
use App\Api\Resource\Cli\CliDeviceRefResource;
use App\Api\Resource\Cli\CliMeDeviceResource;
use App\Api\Resource\Cli\CliMeResource;
use App\Api\Resource\Cli\CliMeServerResource;
use App\Api\Resource\Cli\CliMeUserResource;
use App\Api\Resource\Cli\CliSessionMercureResource;
use App\Api\Resource\Cli\CliSessionRefResource;
use App\Api\Resource\Cli\CliSessionResource;
use App\Api\Resource\Cli\CliSessionServerResource;
use App\Api\Resource\ProblemResource;
use App\Api\Resource\UsageResource;
use App\Attachment\UploadValidator;
use App\Audit\AuditLogger;
use App\Audit\AuditTarget;
use App\Cli\CurrentDevice;
use App\Dto\CliSessionAnnounceRequest;
use App\Entity\DeviceSession;
use App\Entity\User;
use App\Entity\UserDevice;
use App\Enum\AuditAction;
use App\Mcp\McpSnapshotBuilder;
use App\Mercure\DeviceMercureTokenFactory;
use App\Quota\TokenQuotaManager;
use App\Repository\DeviceSessionRepository;
use Doctrine\ORM\EntityManagerInterface;
use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\Mercure\HubInterface;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Serializer\Normalizer\NormalizerInterface;
use Symfony\Component\Uid\Uuid;

// stateless, api firewall — every route here requires a valid, non-revoked device token.
#[Route('/api/cli', name: 'api_cli_')]
final class CliSessionController extends AbstractController
{
    // a process not seen for a day is gone for good; sixteen live ones is far beyond any real use
    private const string PURGE_AFTER = '-24 hours';
    private const int MAX_SESSIONS = 16;
    private const string ALIVE_WITHIN = '-5 minutes';

    public function __construct(
        private readonly CurrentDevice $currentDevice,
        private readonly EntityManagerInterface $em,
        private readonly HubInterface $hub,
        private readonly DeviceMercureTokenFactory $tokenFactory,
        private readonly RateLimitGuard $rateLimit,
        #[Autowire(service: 'limiter.device_session')]
        private readonly RateLimiterFactory $sessionLimiter,
        private readonly DeviceSessionRepository $sessions,
        private readonly NormalizerInterface $normalizer,
        private readonly ClockInterface $clock,
        #[Autowire('%env(default::ADA_VERSION)%')]
        private readonly ?string $version = null,
        #[Autowire('%env(default::ADA_CLI_MIN_VERSION)%')]
        private readonly ?string $minCliVersion = null,
        #[Autowire('%env(int:ada:ADA_CONTEXT_BUDGET_TOKENS)%')]
        private readonly int $contextBudgetTokens = 0,
    ) {
    }

    /**
     * The CLI's own `tools/list` result, announced directly — no network round-trip is made to
     * fetch it (see App\Mcp\McpSnapshotBuilder). Renews the appareil's Mercure JWT too, so the CLI
     * can call this again on a long-running TUI session before its previous token expires.
     */
    #[Route('/session', name: 'session_announce', methods: ['POST'])]
    #[OA\Parameter(name: 'X-Ada-Session', in: 'header', required: false, description: 'A UUID the CLI generates once per process: the tools, the Mercure topic and the presence then belong to this process instead of the whole device', schema: new OA\Schema(type: 'string', format: 'uuid'))]
    #[OA\Response(response: 426, description: '`upgrade_required`: the CLI is older than ADA_CLI_MIN_VERSION', content: new OA\JsonContent(ref: new Model(type: ProblemResource::class)))]
    #[OA\Response(response: 200, description: 'The device is registered; the Mercure subscription to listen on (and the `session`, when the request carried the header)', content: new OA\JsonContent(ref: new Model(type: CliSessionResource::class)))]
    #[OA\Response(response: 400, description: '`invalid_tools`: the announced tool list is not valid; `invalid_session`: the header is not a UUID', content: new OA\JsonContent(ref: new Model(type: ProblemResource::class)))]
    #[OA\Response(response: 429, description: 'Too many requests, or `too_many_requests`/too many live sessions on the device', content: new OA\JsonContent(ref: new Model(type: ProblemResource::class)))]
    public function announce(#[MapRequestPayload] CliSessionAnnounceRequest $payload): JsonResponse
    {
        $device = $this->currentDevice->requireDevice();

        $this->rateLimit->consume($this->sessionLimiter, (string) $device->getPublicId());

        try {
            $snapshot = McpSnapshotBuilder::build($device, array_map($this->toRawTool(...), $payload->tools));
        } catch (\RuntimeException $e) {
            throw new ApiProblemException(Response::HTTP_BAD_REQUEST, 'invalid_tools', $e->getMessage());
        }

        $session = null;
        $sessionId = $this->currentDevice->sessionPublicId();
        if (null !== $sessionId) {
            $session = $this->openSession($device, $sessionId);
            $session->setToolsSnapshot($snapshot);
            // the device-wide snapshot would otherwise stay behind for conversations bound to no session,
            // pointing at a topic nobody listens on
            $device->setToolsSnapshot(null);
        } else {
            $device->setToolsSnapshot($snapshot);
        }
        $device->setCliVersion($payload->cliVersion);
        $device->setPlatform($payload->platform);
        $this->em->flush();

        $subscription = $this->tokenFactory->forSession($device, $session);

        $data = $this->normalizer->normalize(new CliSessionResource(
            new CliSessionMercureResource($this->hub->getPublicUrl(), $subscription->jwt, $subscription->topics),
            new CliDeviceRefResource((string) $device->getPublicId(), $device->getSlug()),
            new CliSessionServerResource($this->minCliVersion),
            null === $session ? null : new CliSessionRefResource((string) $session->getPublicId()),
        ));
        if (null === $session && \is_array($data)) {
            unset($data['session']);
        }

        return new JsonResponse($data);
    }

    private function openSession(UserDevice $device, Uuid $publicId): DeviceSession
    {
        $now = $this->clock->now();
        $this->sessions->purgeStale($device, $now->modify(self::PURGE_AFTER));

        $session = $this->sessions->findOneByDeviceAndPublicId($device, $publicId);
        if (null === $session) {
            if ($this->sessions->countAlive($device, $now->modify(self::ALIVE_WITHIN)) >= self::MAX_SESSIONS) {
                throw new ApiProblemException(Response::HTTP_TOO_MANY_REQUESTS, 'too_many_sessions', 'Too many ada processes are running on this device.');
            }
            $session = new DeviceSession($device, $publicId, $now);
            $this->em->persist($session);
        }

        return $session->touch($now);
    }

    #[Route('/session/close', name: 'session_close', methods: ['POST'])]
    #[OA\Parameter(name: 'X-Ada-Session', in: 'header', required: false, description: 'The session to close', schema: new OA\Schema(type: 'string', format: 'uuid'))]
    #[OA\Response(response: 426, description: '`upgrade_required`: the CLI is older than ADA_CLI_MIN_VERSION', content: new OA\JsonContent(ref: new Model(type: ProblemResource::class)))]
    #[OA\Response(response: 204, description: 'The process is gone: its tools stop being offered at once. Idempotent, and a no-op for an unknown or absent session')]
    #[OA\Response(response: 400, description: '`invalid_session`: the header is not a UUID', content: new OA\JsonContent(ref: new Model(type: ProblemResource::class)))]
    public function closeSession(): void
    {
        $session = $this->currentDevice->session();
        if (null !== $session) {
            $session->close();
            $this->em->flush();
        }
    }

    /**
     * @param array{name: string, title?: ?string, description?: ?string, inputSchema?: array<string, mixed>, annotations?: array{readOnlyHint?: bool}} $tool
     *
     * @return array{name: string, title: ?string, description: ?string, input_schema: array<string, mixed>, read_only: ?bool}
     */
    private function toRawTool(array $tool): array
    {
        return [
            'name' => $tool['name'],
            'title' => $tool['title'] ?? null,
            'description' => $tool['description'] ?? null,
            'input_schema' => $tool['inputSchema'] ?? [],
            'read_only' => $tool['annotations']['readOnlyHint'] ?? null,
        ];
    }

    #[Route('/me', name: 'me', methods: ['GET'])]
    #[OA\Response(response: 426, description: '`upgrade_required`: the CLI is older than ADA_CLI_MIN_VERSION', content: new OA\JsonContent(ref: new Model(type: ProblemResource::class)))]
    #[OA\Response(response: 200, description: 'The authenticated user, device, server versions and context budget, and the monthly token usage', content: new OA\JsonContent(ref: new Model(type: CliMeResource::class)))]
    public function me(#[CurrentUser] User $user, TokenQuotaManager $quotaManager, UploadValidator $uploadValidator): JsonResponse
    {
        $device = $this->currentDevice->requireDevice();
        $usage = $quotaManager->getUsage($user);

        return $this->json(new CliMeResource(
            new CliMeUserResource($user->getEmail(), $user->getFullName()),
            new CliMeDeviceResource((string) $device->getPublicId(), $device->getSlug(), $device->getName(), $device->getPlatform(), $device->getTrust()->value),
            new CliMeServerResource($this->version, $this->minCliVersion, $this->contextBudgetTokens > 0 ? $this->contextBudgetTokens : null, $uploadValidator->limits()),
            new UsageResource($usage->inputUsed, $usage->inputQuota, $usage->outputUsed, $usage->outputQuota, $usage->isExhausted, $usage->resetDate->format(\DATE_ATOM)),
        ));
    }

    #[Route('/session', name: 'session_delete', methods: ['DELETE'])]
    #[OA\Response(response: 426, description: '`upgrade_required`: the CLI is older than ADA_CLI_MIN_VERSION', content: new OA\JsonContent(ref: new Model(type: ProblemResource::class)))]
    #[OA\Response(response: 204, description: 'The device session is revoked')]
    public function deleteSession(AuditLogger $audit): void
    {
        $device = $this->currentDevice->requireDevice();
        $device->setRevokedAt(new \DateTimeImmutable());
        $this->em->flush();
        $audit->record(AuditAction::DEVICE_REVOKED, $device->getUser(), target: new AuditTarget('device', $device->getId(), $device->getName()));
    }
}

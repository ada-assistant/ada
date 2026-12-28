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
use App\Api\Resource\ProblemResource;
use App\Cli\CurrentDevice;
use App\Repository\DeviceRpcCallRepository;
use Doctrine\ORM\EntityManagerInterface;
use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\Routing\Attribute\Route;

/**
 * `POST /api/cli/rpc` — the CLI's answer to a JSON-RPC request App\Mcp\Transport\ReverseTransport
 * published on its device topic. Writes straight into App\Entity\DeviceRpcCall; the worker
 * (blocked inside the tool call, a different PHP process) picks it up by polling
 * App\Repository\DeviceRpcCallRepository::pollResponse(). Responds 204 immediately either way —
 * this endpoint never waits on the worker, the two are fully decoupled.
 */
#[Route('/api/cli/rpc', name: 'api_cli_rpc', methods: ['POST'])]
final class DeviceRpcController extends AbstractController
{
    // the encrypted, base64'd column (EncryptedStringType, unbounded text — see
    // App\Entity\DeviceRpcCall) comfortably fits this with room to spare; the real point of the
    // cap is bounding the worst case (a device gone rogue, or simply a very chatty tool result)
    // rather than sizing exactly to the column
    private const int MAX_BODY_BYTES = 262_144;

    public function __construct(
        private readonly CurrentDevice $currentDevice,
        private readonly DeviceRpcCallRepository $rpcCalls,
        private readonly EntityManagerInterface $em,
        private readonly RateLimitGuard $rateLimit,
        #[Autowire(service: 'limiter.device_rpc')]
        private readonly RateLimiterFactory $limiter,
    ) {
    }

    #[OA\Response(response: 426, description: '`upgrade_required`: the CLI is older than ADA_CLI_MIN_VERSION', content: new OA\JsonContent(ref: new Model(type: ProblemResource::class)))]
    #[OA\Response(response: 204, description: 'The JSON-RPC response is stored for the waiting worker')]
    #[OA\Response(response: 400, description: '`invalid_json`, `missing_id` or `not_a_response`', content: new OA\JsonContent(ref: new Model(type: ProblemResource::class)))]
    #[OA\Response(response: 404, description: '`unknown_request`: no pending request with this id for the device', content: new OA\JsonContent(ref: new Model(type: ProblemResource::class)))]
    #[OA\Response(response: 409, description: '`already_answered`', content: new OA\JsonContent(ref: new Model(type: ProblemResource::class)))]
    #[OA\Response(response: 413, description: '`payload_too_large`', content: new OA\JsonContent(ref: new Model(type: ProblemResource::class)))]
    #[OA\Response(response: 429, description: 'Too many responses', content: new OA\JsonContent(ref: new Model(type: ProblemResource::class)))]
    public function __invoke(Request $request): void
    {
        $device = $this->currentDevice->requireDevice();

        $this->rateLimit->consume($this->limiter, $this->currentDevice->limiterKey());

        if (\strlen($request->getContent()) > self::MAX_BODY_BYTES) {
            throw new ApiProblemException(Response::HTTP_REQUEST_ENTITY_TOO_LARGE, 'payload_too_large');
        }

        try {
            $decoded = json_decode($request->getContent(), true, flags: \JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw new ApiProblemException(Response::HTTP_BAD_REQUEST, 'invalid_json', 'The request body is not valid JSON.');
        }

        if (!\is_array($decoded) || !isset($decoded['id']) || !\is_scalar($decoded['id'])) {
            throw new ApiProblemException(Response::HTTP_BAD_REQUEST, 'missing_id', 'A JSON-RPC response must carry the scalar "id" of the request it answers.');
        }

        // a JSON-RPC *response* carries exactly one of "result"/"error", never "method" — the
        // latter would mean the device sent a request, not an answer. App\Mcp\Transport\ReverseTransport
        // feeds this straight into the vendor SDK's own message parsing (BaseTransport::handleMessage()),
        // which would otherwise treat a stray request as one to answer itself — and
        // App\Repository\DeviceRpcCallRepository::create() rejecting the id it is currently
        // waiting on (see its own docblock) closes the EntityManager for the rest of the turn.
        $isResponseShaped = '2.0' === ($decoded['jsonrpc'] ?? null)
            && !\array_key_exists('method', $decoded)
            && (\array_key_exists('result', $decoded) xor \array_key_exists('error', $decoded));
        if (!$isResponseShaped) {
            throw new ApiProblemException(Response::HTTP_BAD_REQUEST, 'not_a_response', 'A JSON-RPC response must carry exactly one of "result" or "error", and no "method".');
        }

        $call = $this->rpcCalls->findByDeviceAndRequestId($device, (string) $decoded['id']);
        if (null === $call) {
            throw new ApiProblemException(Response::HTTP_NOT_FOUND, 'unknown_request', 'No pending request with this id for the current device.');
        }

        if ($call->isAnswered()) {
            throw new ApiProblemException(Response::HTTP_CONFLICT, 'already_answered', 'This request already has a response.');
        }

        $call->setResponse($decoded);
        // a command that ran for minutes kept the process from heartbeating: its answer proves it is
        // alive, before the next round asks whether the device still lends its tools
        $now = new \DateTimeImmutable();
        $this->currentDevice->session()?->touch($now);
        $device->setLastSeenAt($now);
        $this->em->flush();
    }
}

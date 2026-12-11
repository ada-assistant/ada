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

use App\Api\Resource\Cli\CliDeviceCodeResource;
use App\Api\Resource\Cli\CliDeviceTokenResource;
use App\Api\Resource\Cli\CliTokenDeviceResource;
use App\Dto\DeviceCodeRequest;
use App\Dto\DeviceTokenRequest;
use App\Entity\DeviceAuthorizationRequest;
use App\Enum\DeviceAuthorizationStatus;
use App\Http\AppUrl;
use App\Repository\DeviceAuthorizationRequestRepository;
use App\Service\UserCodeGenerator;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\Routing\Attribute\Route;

/**
 * RFC 8628 device authorization grant, public endpoints (no session, no user yet).
 */
#[Route('/api/cli/device', name: 'api_cli_device_')]
final class DeviceAuthorizationController extends AbstractController
{
    private const int EXPIRES_IN = 600;
    private const int INTERVAL = 5;

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly DeviceAuthorizationRequestRepository $requests,
        private readonly UserCodeGenerator $userCodeGenerator,
        private readonly AppUrl $appUrl,
        #[Autowire(service: 'limiter.device_code_request')]
        private readonly RateLimiterFactory $deviceCodeRequestLimiter,
        #[Autowire(service: 'limiter.device_code_poll')]
        private readonly RateLimiterFactory $deviceCodePollLimiter,
        #[Autowire(service: 'limiter.device_token_ip')]
        private readonly RateLimiterFactory $deviceTokenIpLimiter,
    ) {
    }

    #[Route('/code', name: 'code', methods: ['POST'])]
    #[OA\Response(response: 200, description: 'The RFC 8628 device authorization: show the user code, then poll /device/token', content: new OA\JsonContent(ref: new Model(type: CliDeviceCodeResource::class)))]
    #[OA\Response(response: 429, description: 'RFC 8628: `{"error": "too_many_requests"}`', content: new OA\JsonContent(properties: [new OA\Property(property: 'error', type: 'string', enum: ['too_many_requests'])]))]
    public function code(#[MapRequestPayload] DeviceCodeRequest $payload, Request $request): JsonResponse
    {
        $limit = $this->deviceCodeRequestLimiter->create($request->getClientIp())->consume();
        if (!$limit->isAccepted()) {
            return new JsonResponse(['error' => 'too_many_requests'], Response::HTTP_TOO_MANY_REQUESTS);
        }

        $deviceCode = $this->generateDeviceCode();
        $userCode = $this->generateUniqueUserCode();
        $now = new \DateTimeImmutable();

        $authorizationRequest = (new DeviceAuthorizationRequest())
            ->setDeviceCodeHash(hash('sha256', $deviceCode))
            ->setUserCode($userCode)
            ->setDeviceName($payload->deviceName)
            ->setPlatform($payload->platform)
            ->setCliVersion($payload->cliVersion)
            ->setRequestIp($request->getClientIp())
            ->setExpiresAt($now->modify('+'.self::EXPIRES_IN.' seconds'));

        $this->em->persist($authorizationRequest);
        $this->em->flush();

        $verificationUri = $this->appUrl->absolute('/devices/verify');
        $verificationUriComplete = $this->appUrl->absolute('/devices/verify?user_code='.urlencode($userCode));

        return $this->json(new CliDeviceCodeResource(
            $deviceCode,
            $this->userCodeGenerator->format($userCode),
            $verificationUri,
            $verificationUriComplete,
            self::EXPIRES_IN,
            self::INTERVAL,
        ));
    }

    #[Route('/token', name: 'token', methods: ['POST'])]
    #[OA\Response(response: 200, description: 'The device token, handed out exactly once', content: new OA\JsonContent(ref: new Model(type: CliDeviceTokenResource::class)))]
    #[OA\Response(response: 400, description: 'RFC 8628: the grant is not (yet) redeemable', content: new OA\JsonContent(properties: [new OA\Property(property: 'error', type: 'string', enum: ['authorization_pending', 'slow_down', 'access_denied', 'expired_token'])]))]
    #[OA\Response(response: 429, description: 'RFC 8628: `{"error": "too_many_requests"}`', content: new OA\JsonContent(properties: [new OA\Property(property: 'error', type: 'string', enum: ['too_many_requests'])]))]
    public function token(#[MapRequestPayload] DeviceTokenRequest $payload, Request $request): JsonResponse
    {
        // per-code slow_down (RFC 8628 §3.5) is not a mutual-exclusion mechanism against volume:
        // every distinct (bogus) device_code gets its own fresh bucket, so an anonymous caller —
        // this endpoint requires no auth — could otherwise issue unlimited requests overall.
        $ipLimit = $this->deviceTokenIpLimiter->create($request->getClientIp() ?? 'unknown')->consume();
        if (!$ipLimit->isAccepted()) {
            return new JsonResponse(['error' => 'too_many_requests'], Response::HTTP_TOO_MANY_REQUESTS);
        }

        $limit = $this->deviceCodePollLimiter->create(hash('sha256', $payload->deviceCode))->consume();
        if (!$limit->isAccepted()) {
            return new JsonResponse(['error' => 'slow_down'], Response::HTTP_BAD_REQUEST);
        }

        $authorizationRequest = $this->requests->findOneByDeviceCodeHash(hash('sha256', $payload->deviceCode));
        if (null === $authorizationRequest) {
            return new JsonResponse(['error' => 'expired_token'], Response::HTTP_BAD_REQUEST);
        }

        // locked and re-read inside the transaction: the `device_code_poll` limiter above (1 per
        // 5s per code) makes two concurrent polls unlikely, but it is a rate limit, not mutual
        // exclusion — without the lock, two requests racing past the PENDING-status match above
        // (evaluated on the stale-by-then $authorizationRequest fetched before the lock) could
        // both reach consumeApprovedRequest() and both receive the one-time access_token.
        //
        // this file is in igor.json's exclude list: its worker-mode heuristic flags any closure
        // captured with use() and handed to an injected service's method as a potential state
        // leak, which is the standard, correct way to call Doctrine's own wrapInTransaction() —
        // the closure runs synchronously within this call and is never stored as service state.
        return $this->em->wrapInTransaction(function () use ($authorizationRequest): JsonResponse {
            $locked = $this->em->find(DeviceAuthorizationRequest::class, $authorizationRequest->getId(), LockMode::PESSIMISTIC_WRITE);
            if (null === $locked) {
                return new JsonResponse(['error' => 'expired_token'], Response::HTTP_BAD_REQUEST);
            }

            $now = new \DateTimeImmutable();
            // unconditional: RFC 8628 §3.5 ties expired_token to expires_in, not to "still
            // pending". An APPROVED-but-never-polled request (the CLI crashed, or the terminal
            // was closed between approving in the browser and the CLI's own poll) must not stay
            // redeemable past the 600s the device_code was ever supposed to live for — bounding
            // it only when PENDING left the access_token retrievable for as long as
            // App\MessageHandler\PurgeExpiredDeviceAuthorizationsHandler's own 7-day sweep hadn't
            // yet run.
            if ($locked->isExpired($now)) {
                return new JsonResponse(['error' => 'expired_token'], Response::HTTP_BAD_REQUEST);
            }

            return match ($locked->getStatus()) {
                DeviceAuthorizationStatus::PENDING => new JsonResponse(['error' => 'authorization_pending'], Response::HTTP_BAD_REQUEST),
                DeviceAuthorizationStatus::DENIED => new JsonResponse(['error' => 'access_denied'], Response::HTTP_BAD_REQUEST),
                DeviceAuthorizationStatus::CONSUMED => new JsonResponse(['error' => 'expired_token'], Response::HTTP_BAD_REQUEST),
                DeviceAuthorizationStatus::APPROVED => $this->consumeApprovedRequest($locked),
            };
        });
    }

    // the token is handed out exactly once: status flips to CONSUMED and the encrypted plaintext
    // is cleared before the response leaves, so a crash between the two can never replay it
    private function consumeApprovedRequest(DeviceAuthorizationRequest $authorizationRequest): JsonResponse
    {
        $token = $authorizationRequest->getIssuedToken();
        $device = $authorizationRequest->getIssuedDevice();

        if (null === $token || null === $device) {
            return new JsonResponse(['error' => 'expired_token'], Response::HTTP_BAD_REQUEST);
        }

        $response = $this->json(new CliDeviceTokenResource(
            $token,
            'Bearer',
            new CliTokenDeviceResource((string) $device->getPublicId(), $device->getSlug(), $device->getName()),
        ));

        $authorizationRequest->setStatus(DeviceAuthorizationStatus::CONSUMED);
        $authorizationRequest->setIssuedToken(null);
        $this->em->flush();

        return $response;
    }

    private function generateDeviceCode(): string
    {
        return rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
    }

    private function generateUniqueUserCode(): string
    {
        do {
            $userCode = $this->userCodeGenerator->generate();
        } while (null !== $this->requests->findPendingByNormalizedUserCode($userCode, new \DateTimeImmutable()));

        return $userCode;
    }
}

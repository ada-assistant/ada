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

namespace App\Controller\Api\Web;

use App\Api\Presenter\SecurityPresenter;
use App\Api\Problem\ApiProblemException;
use App\Api\RateLimitGuard;
use App\Api\Resource\DeviceResource;
use App\Api\Resource\DeviceVerificationResource;
use App\Api\Resource\ProblemResource;
use App\Api\ViolationFactory;
use App\Audit\AuditLogger;
use App\Audit\AuditTarget;
use App\Cli\DeviceApprover;
use App\Dto\Web\DeviceVerifyRequest;
use App\Entity\DeviceAuthorizationRequest;
use App\Entity\User;
use App\Enum\AuditAction;
use App\Enum\DeviceAuthorizationStatus;
use App\Repository\DeviceAuthorizationRequestRepository;
use App\Service\UserCodeGenerator;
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
use Symfony\Component\Security\Core\Authorization\Voter\AuthenticatedVoter;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * The RFC 8628 verification flow for the SPA. Any authenticated user may approve a code they were
 * shown: the proof is knowing the short-lived code, typed in this very session. Every step needs a
 * login less than 15 minutes old (403 `reauth_required` otherwise).
 */
#[Route('/api/web/devices/verify', name: 'api_web_device_verify_', defaults: ['_format' => 'json'])]
final class DeviceVerificationController extends AbstractController
{
    public function __construct(
        private readonly DeviceAuthorizationRequestRepository $requests,
        private readonly UserCodeGenerator $userCodeGenerator,
        private readonly DeviceApprover $approver,
        private readonly SecurityPresenter $presenter,
        private readonly ViolationFactory $violations,
        private readonly RateLimitGuard $rateLimit,
        private readonly EntityManagerInterface $em,
        #[Autowire(service: 'limiter.device_verify')]
        private readonly RateLimiterFactory $verifyLimiter,
    ) {
    }

    #[Route('', name: 'submit', methods: ['POST'])]
    #[OA\Response(response: 200, description: 'The terminal waiting for approval', content: new OA\JsonContent(ref: new Model(type: DeviceVerificationResource::class)))]
    #[OA\Response(response: 403, description: '`reauth_required`: the login is older than 15 minutes', content: new OA\JsonContent(ref: new Model(type: ProblemResource::class)))]
    #[OA\Response(response: 422, description: 'No pending request matches this code', content: new OA\JsonContent(ref: new Model(type: ProblemResource::class)))]
    #[OA\Response(response: 429, description: 'Too many attempts', content: new OA\JsonContent(ref: new Model(type: ProblemResource::class)))]
    #[IsGranted(AuthenticatedVoter::IS_AUTHENTICATED_VERY_RECENTLY)]
    public function submit(Request $request, #[MapRequestPayload] DeviceVerifyRequest $payload, #[CurrentUser] User $user): JsonResponse
    {
        // user_code is 8 letters over a 20-letter alphabet (~34.6 bits): guessing is bounded per user
        $this->rateLimit->consume($this->verifyLimiter, (string) $user->getUserIdentifier());

        $authorizationRequest = $this->requests->findPendingByNormalizedUserCode(
            $this->userCodeGenerator->normalize($payload->userCode),
            new \DateTimeImmutable(),
        ) ?? throw $this->violations->unprocessable('user_code', 'device_verify.flash.invalid_code', null, [], 'messages');

        $request->getSession()->set(DeviceApprover::PENDING_ID_SESSION_KEY, $authorizationRequest->getId());

        return $this->json(new DeviceVerificationResource(
            $authorizationRequest->getId(),
            (string) $authorizationRequest->getDeviceName(),
            (string) $authorizationRequest->getPlatform(),
            $authorizationRequest->getCliVersion(),
            $authorizationRequest->getRequestIp(),
            $authorizationRequest->getCreatedAt()?->format(\DATE_ATOM),
            $authorizationRequest->getExpiresAt()?->format(\DATE_ATOM),
        ));
    }

    #[Route('/{id}/approve', name: 'approve', requirements: ['id' => '\d+'], methods: ['POST'])]
    #[OA\Response(response: 200, description: 'The device that was linked; the CLI collects its token on its next poll', content: new OA\JsonContent(ref: new Model(type: DeviceResource::class)))]
    #[OA\Response(response: 403, description: '`reauth_required`: the login is older than 15 minutes', content: new OA\JsonContent(ref: new Model(type: ProblemResource::class)))]
    #[OA\Response(response: 409, description: '`unverified` (the code was not typed in this session) or `not_pending` (already decided, or expired)', content: new OA\JsonContent(ref: new Model(type: ProblemResource::class)))]
    #[IsGranted(AuthenticatedVoter::IS_AUTHENTICATED_VERY_RECENTLY)]
    public function approve(Request $request, DeviceAuthorizationRequest $authorization, #[CurrentUser] User $user): JsonResponse
    {
        if (!$this->approver->wasSubmittedIn($request->getSession(), $authorization)) {
            throw new ApiProblemException(Response::HTTP_CONFLICT, 'unverified');
        }

        $device = $this->approver->approve($authorization, $user);
        if (null === $device) {
            throw new ApiProblemException(Response::HTTP_CONFLICT, 'not_pending');
        }

        $request->getSession()->remove(DeviceApprover::PENDING_ID_SESSION_KEY);

        return $this->json($this->presenter->device($device));
    }

    #[Route('/{id}/deny', name: 'deny', requirements: ['id' => '\d+'], methods: ['POST'])]
    #[OA\Response(response: 204, description: 'The request is denied (replaying it changes nothing)')]
    #[OA\Response(response: 403, description: '`reauth_required`: the login is older than 15 minutes', content: new OA\JsonContent(ref: new Model(type: ProblemResource::class)))]
    #[OA\Response(response: 409, description: '`unverified`: the code was not typed in this session', content: new OA\JsonContent(ref: new Model(type: ProblemResource::class)))]
    #[IsGranted(AuthenticatedVoter::IS_AUTHENTICATED_VERY_RECENTLY)]
    public function deny(Request $request, DeviceAuthorizationRequest $authorization, AuditLogger $audit, #[CurrentUser] User $user): void
    {
        if (!$this->approver->wasSubmittedIn($request->getSession(), $authorization)) {
            throw new ApiProblemException(Response::HTTP_CONFLICT, 'unverified');
        }

        if (DeviceAuthorizationStatus::PENDING === $authorization->getStatus()) {
            $authorization->setStatus(DeviceAuthorizationStatus::DENIED);
            $this->em->flush();
            $audit->record(AuditAction::DEVICE_DENIED, $user, target: new AuditTarget('device', label: $authorization->getDeviceName()));
        }

        $request->getSession()->remove(DeviceApprover::PENDING_ID_SESSION_KEY);
    }
}

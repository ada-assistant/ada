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

use App\Api\Problem\ApiProblemException;
use App\Api\RateLimitGuard;
use App\Api\Resource\ProblemResource;
use App\Api\Resource\TotpRecoveryCodesResource;
use App\Api\Resource\TotpSetupResource;
use App\Api\Resource\TotpStatusResource;
use App\Api\ViolationFactory;
use App\Audit\AuditLogger;
use App\Dto\Web\TotpCodeRequest;
use App\Entity\User;
use App\Enum\AuditAction;
use App\Security\Totp\TotpManager;
use App\Security\WebSessionRegistry;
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
 * The authenticator app asked for after a password (never after a passkey). Every change needs a
 * recent sign-in: a hijacked session must neither remove the second factor nor read new recovery codes.
 */
#[Route('/api/web/me/totp', name: 'api_web_me_totp_', defaults: ['_format' => 'json'])]
final class TotpController extends AbstractController
{
    public function __construct(
        private readonly TotpManager $totp,
        private readonly RateLimitGuard $rateLimit,
        private readonly ViolationFactory $violations,
        #[Autowire(service: 'limiter.web_totp')]
        private readonly RateLimiterFactory $limiter,
        private readonly AuditLogger $audit,
    ) {
    }

    #[Route('', name: 'status', methods: ['GET'])]
    #[OA\Response(response: 200, description: 'Whether an authenticator app protects the account', content: new OA\JsonContent(ref: new Model(type: TotpStatusResource::class)))]
    public function status(#[CurrentUser] User $user): JsonResponse
    {
        return $this->json($this->present($user));
    }

    #[Route('/setup', name: 'setup', methods: ['POST'])]
    #[OA\Response(response: 200, description: 'A new secret to scan; nothing changes at login until `enable` saw a code from it', content: new OA\JsonContent(ref: new Model(type: TotpSetupResource::class)))]
    #[OA\Response(response: 409, description: '`totp_enabled`: an authenticator app is already set up', content: new OA\JsonContent(ref: new Model(type: ProblemResource::class)))]
    #[OA\Response(response: 403, description: '`reauth_required`: the last sign-in with a password or a passkey is too old', content: new OA\JsonContent(ref: new Model(type: ProblemResource::class)))]
    #[IsGranted(AuthenticatedVoter::IS_AUTHENTICATED_VERY_RECENTLY)]
    public function setup(#[CurrentUser] User $user): JsonResponse
    {
        if ($this->totp->isEnabled($user)) {
            throw new ApiProblemException(Response::HTTP_CONFLICT, 'totp_enabled');
        }

        $setup = $this->totp->beginSetup($user);

        return $this->json(new TotpSetupResource($setup['secret'], $setup['uri']));
    }

    #[Route('/enable', name: 'enable', methods: ['POST'])]
    #[OA\Response(response: 200, description: 'The app is now asked for at login and every other session is closed; the recovery codes are shown this once', content: new OA\JsonContent(ref: new Model(type: TotpRecoveryCodesResource::class)))]
    #[OA\Response(response: 429, description: 'Too many attempts', content: new OA\JsonContent(ref: new Model(type: ProblemResource::class)))]
    #[OA\Response(response: 403, description: '`reauth_required`: the last sign-in with a password or a passkey is too old', content: new OA\JsonContent(ref: new Model(type: ProblemResource::class)))]
    #[IsGranted(AuthenticatedVoter::IS_AUTHENTICATED_VERY_RECENTLY)]
    public function enable(#[MapRequestPayload] TotpCodeRequest $payload, Request $request, WebSessionRegistry $sessions, #[CurrentUser] User $user): JsonResponse
    {
        $this->rateLimit->consume($this->limiter, (string) $user->getId());

        $codes = $this->totp->confirmSetup($user, $payload->code);
        if (null === $codes) {
            throw $this->violations->unprocessable('code', 'validator.totp.invalid');
        }
        // a session or a remember-me cookie from before would keep signing in without a code
        $sessions->closeOthers($user, $sessions->current($request));
        $this->audit->record(AuditAction::TOTP_ENABLED, $user);

        return $this->json(new TotpRecoveryCodesResource($codes));
    }

    #[Route('/recovery-codes', name: 'recovery_codes', methods: ['POST'])]
    #[OA\Response(response: 200, description: 'New recovery codes; the previous ones stop working', content: new OA\JsonContent(ref: new Model(type: TotpRecoveryCodesResource::class)))]
    #[OA\Response(response: 409, description: '`totp_disabled`: no authenticator app is set up', content: new OA\JsonContent(ref: new Model(type: ProblemResource::class)))]
    #[OA\Response(response: 403, description: '`reauth_required`: the last sign-in with a password or a passkey is too old', content: new OA\JsonContent(ref: new Model(type: ProblemResource::class)))]
    #[IsGranted(AuthenticatedVoter::IS_AUTHENTICATED_VERY_RECENTLY)]
    public function recoveryCodes(#[CurrentUser] User $user): JsonResponse
    {
        $codes = $this->totp->regenerateRecoveryCodes($user);
        if (null === $codes) {
            throw new ApiProblemException(Response::HTTP_CONFLICT, 'totp_disabled');
        }
        $this->audit->record(AuditAction::TOTP_RECOVERY_REGENERATED, $user);

        return $this->json(new TotpRecoveryCodesResource($codes));
    }

    #[Route('', name: 'disable', methods: ['DELETE'])]
    #[OA\Response(response: 204, description: 'The authenticator app is removed: a password is enough again')]
    #[OA\Response(response: 403, description: '`reauth_required`: the last sign-in with a password or a passkey is too old', content: new OA\JsonContent(ref: new Model(type: ProblemResource::class)))]
    #[IsGranted(AuthenticatedVoter::IS_AUTHENTICATED_VERY_RECENTLY)]
    public function disable(#[CurrentUser] User $user): void
    {
        if (!$this->totp->isEnabled($user)) {
            return;
        }
        $this->totp->disable($user);
        $this->audit->record(AuditAction::TOTP_DISABLED, $user);
    }

    private function present(User $user): TotpStatusResource
    {
        $credential = $this->totp->find($user);
        if (true !== $credential?->isEnabled()) {
            return new TotpStatusResource(false, null, 0);
        }

        return new TotpStatusResource(true, $credential->getEnabledAt()?->format(\DATE_ATOM), \count($credential->getRecoveryCodes()));
    }
}

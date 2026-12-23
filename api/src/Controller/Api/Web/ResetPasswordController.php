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

use App\Api\RateLimitGuard;
use App\Api\Resource\ProblemResource;
use App\Api\ViolationFactory;
use App\Audit\AuditLogger;
use App\Dto\Web\ResetPasswordConfirmation;
use App\Dto\Web\ResetPasswordRequest;
use App\Entity\User;
use App\Enum\AuditAction;
use App\Mailer\Mailer;
use App\Repository\UserRepository;
use App\Security\BrowserRecognition;
use App\Security\SecurityAlerts;
use App\Security\WebSessionRegistry;
use App\User\UserAdministration;
use Doctrine\ORM\EntityManagerInterface;
use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\Routing\Attribute\Route;
use SymfonyCasts\Bundle\ResetPassword\Exception\ResetPasswordExceptionInterface;
use SymfonyCasts\Bundle\ResetPassword\ResetPasswordHelperInterface;

#[Route('/api/web/reset-password', name: 'api_web_reset_password_', defaults: ['_format' => 'json'])]
final class ResetPasswordController extends AbstractController
{
    public function __construct(
        private readonly ResetPasswordHelperInterface $resetPasswordHelper,
        private readonly EntityManagerInterface $em,
        private readonly ViolationFactory $violations,
        private readonly RateLimitGuard $rateLimit,
        #[Autowire(service: 'limiter.web_reset_password_request')]
        private readonly RateLimiterFactory $requestLimiter,
        #[Autowire(service: 'limiter.web_reset_password_reset')]
        private readonly RateLimiterFactory $resetLimiter,
    ) {
    }

    // always 202, whether or not the address belongs to an account: the answer must not tell
    #[Route('/request', name: 'request', methods: ['POST'])]
    #[OA\Response(response: 202, description: 'Accepted, whether or not the address has an account')]
    public function request(Request $request, #[MapRequestPayload] ResetPasswordRequest $payload, Mailer $mailer, UserRepository $users, UserAdministration $administration): Response
    {
        if (!$this->requestLimiter->create((string) $request->getClientIp())->consume()->isAccepted()) {
            return new Response(status: Response::HTTP_ACCEPTED);
        }

        $user = $users->findOneByEmail($payload->email);

        // held after an administrator changed the address, and as silent as an unknown one
        if ($user instanceof User && !$administration->holdsPasswordReset($user)) {
            try {
                $mailer->sendPasswordReset($user, $this->resetPasswordHelper->generateResetToken($user));
            } catch (ResetPasswordExceptionInterface) {
                // throttled or unavailable: indistinguishable from an unknown address on purpose
            }
        }

        return new Response(status: Response::HTTP_ACCEPTED);
    }

    #[Route('/reset', name: 'reset', methods: ['POST'])]
    #[OA\Response(response: 204, description: 'Password reset; every session of the account is closed')]
    #[OA\Response(response: 429, description: 'Too many attempts from this address', content: new OA\JsonContent(ref: new Model(type: ProblemResource::class)))]
    public function reset(Request $request, #[MapRequestPayload] ResetPasswordConfirmation $payload, UserPasswordHasherInterface $hasher, WebSessionRegistry $sessions, BrowserRecognition $browsers, SecurityAlerts $alerts, AuditLogger $audit): void
    {
        $this->rateLimit->consume($this->resetLimiter, (string) $request->getClientIp());

        try {
            $user = $this->resetPasswordHelper->validateTokenAndFetchUser($payload->token);
        } catch (ResetPasswordExceptionInterface) {
            throw $this->violations->unprocessable('token', 'validator.reset.invalid_token');
        }

        \assert($user instanceof User);

        $this->resetPasswordHelper->removeResetRequest($payload->token);
        $user->setPassword($hasher->hashPassword($user, $payload->password))->setPasswordChangedAt(new \DateTimeImmutable());
        $this->em->flush();
        $sessions->closeEvery($user);
        // whoever got in with the old password has a known browser too
        $browsers->forget($user);
        $browsers->remember($request, $user);
        $audit->record(AuditAction::PASSWORD_RESET, $user);
        $alerts->passwordChanged($user);
    }
}

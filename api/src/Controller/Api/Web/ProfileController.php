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

use App\Ai\Tier\ConfiguredTiers;
use App\Api\Presenter\UserPresenter;
use App\Api\Problem\ApiProblemException;
use App\Api\RateLimitGuard;
use App\Api\Resource\ProblemResource;
use App\Api\Resource\UsageHistoryResource;
use App\Api\Resource\UsageResource;
use App\Api\Resource\UserEnvelopeResource;
use App\Api\ViolationFactory;
use App\Audit\AuditLogger;
use App\Dto\Web\ChangePasswordRequest;
use App\Dto\Web\DeleteAccountRequest;
use App\Dto\Web\UpdatePreferencesRequest;
use App\Dto\Web\UpdateProfileRequest;
use App\Entity\User;
use App\Enum\AuditAction;
use App\Enum\TierSurface;
use App\Quota\TokenQuotaManager;
use App\Quota\UsageReport;
use App\Repository\UserRepository;
use App\Security\BrowserRecognition;
use App\Security\FreshAuthentication;
use App\Security\SecurityAlerts;
use App\Security\WebSessionRegistry;
use App\User\UserAdministration;
use App\User\UserAdministrationException;
use Doctrine\ORM\EntityManagerInterface;
use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Core\Authorization\Voter\AuthenticatedVoter;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[Route('/api/web/me', name: 'api_web_me_', defaults: ['_format' => 'json'])]
final class ProfileController extends AbstractController
{
    /**
     * @param list<string> $enabledLocales
     */
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly UserPresenter $userPresenter,
        private readonly ViolationFactory $violations,
        private readonly RateLimitGuard $rateLimit,
        private readonly ConfiguredTiers $configuredTiers,
        #[Autowire('%kernel.enabled_locales%')]
        private readonly array $enabledLocales,
        #[Autowire(service: 'limiter.web_password_change')]
        private readonly RateLimiterFactory $passwordLimiter,
        #[Autowire(service: 'limiter.web_email_change')]
        private readonly RateLimiterFactory $emailLimiter,
    ) {
    }

    #[Route('', name: 'update', methods: ['PATCH'])]
    #[OA\Response(response: 200, description: 'The updated user; a new e-mail address closes every other session', content: new OA\JsonContent(ref: new Model(type: UserEnvelopeResource::class)))]
    #[OA\Response(response: 403, description: '`reauth_required`: changing the e-mail address needs a recent sign-in', content: new OA\JsonContent(ref: new Model(type: ProblemResource::class)))]
    #[OA\Response(response: 429, description: 'Too many changes of address', content: new OA\JsonContent(ref: new Model(type: ProblemResource::class)))]
    public function update(#[MapRequestPayload] UpdateProfileRequest $payload, Request $request, UserRepository $users, FreshAuthentication $freshAuthentication, WebSessionRegistry $sessions, BrowserRecognition $browsers, SecurityAlerts $alerts, AuditLogger $audit, #[CurrentUser] User $user): JsonResponse
    {
        $previousEmail = (string) $user->getEmail();
        $emailChanges = null !== $payload->email && mb_strtolower($payload->email) !== $user->getEmail();
        if ($emailChanges) {
            // the address is where a password reset goes: a session left open must not be enough to move it
            $freshAuthentication->require();
            $this->rateLimit->consume($this->emailLimiter, (string) $user->getId());

            $existing = $users->findOneByEmail($payload->email);
            if (null !== $existing && $existing->getId() !== $user->getId()) {
                throw $this->violations->unprocessable('email', 'validator.email.taken', $payload->email);
            }

            $user->setEmail($payload->email);
        }

        if (null !== $payload->firstName) {
            $user->setFirstName('' === $payload->firstName ? null : $payload->firstName);
        }
        if (null !== $payload->lastName) {
            $user->setLastName('' === $payload->lastName ? null : $payload->lastName);
        }

        $this->em->flush();
        if ($emailChanges) {
            $sessions->closeOthers($user, $sessions->current($request));
            $browsers->forget($user, $request);
            $audit->record(AuditAction::EMAIL_CHANGED, $user);
            $alerts->emailChanged($user, $previousEmail, $user);
        }

        return $this->json(new UserEnvelopeResource($this->userPresenter->present($user)));
    }

    #[Route('/preferences', name: 'preferences', methods: ['PATCH'])]
    #[OA\Response(response: 200, description: 'The updated user', content: new OA\JsonContent(ref: new Model(type: UserEnvelopeResource::class)))]
    public function preferences(#[MapRequestPayload] UpdatePreferencesRequest $payload, #[CurrentUser] User $user): JsonResponse
    {
        if (null !== $payload->theme) {
            $user->setTheme($payload->theme);
        }

        if (null !== $payload->locale) {
            if ('' !== $payload->locale && !\in_array($payload->locale, $this->enabledLocales, true)) {
                throw $this->violations->unprocessable('locale', 'validator.locale.unsupported', $payload->locale);
            }
            $user->setLocale('' === $payload->locale ? null : $payload->locale);
        }

        if (null !== $payload->memoryGeneration) {
            $user->setMemoryGeneration($payload->memoryGeneration);
        }

        if (null !== $payload->webAccess) {
            $user->setWebAccess($payload->webAccess);
        }

        if (null !== $payload->conversationSearch) {
            $user->setConversationSearch($payload->conversationSearch);
        }

        if (null !== $payload->notificationEmail) {
            $user->setNotificationEmail($payload->notificationEmail);
        }

        if (null !== $payload->timezone) {
            if ('' !== $payload->timezone) {
                try {
                    new \DateTimeZone($payload->timezone);
                } catch (\Exception) {
                    throw $this->violations->unprocessable('timezone', 'validator.timezone.invalid', $payload->timezone);
                }
            }
            $user->setTimezone('' === $payload->timezone ? null : $payload->timezone);
        }

        if (null !== $payload->instructions) {
            $instructions = trim($payload->instructions);
            $user->setInstructions('' === $instructions ? null : $instructions);
        }

        if (null !== $payload->defaultTier) {
            // a tier removed from the configuration clamps to "no preference"
            $user->setDefaultTier(null !== $this->configuredTiers->get($payload->defaultTier, TierSurface::WEB) ? $payload->defaultTier : null);
        }

        $this->em->flush();

        return $this->json(new UserEnvelopeResource($this->userPresenter->present($user)));
    }

    #[Route('/password', name: 'password', methods: ['POST'])]
    #[OA\Response(response: 204, description: 'Password changed, or set on an account that had none; every other session is closed')]
    #[OA\Response(response: 403, description: '`reauth_required`: setting a first password needs a recent sign-in', content: new OA\JsonContent(ref: new Model(type: ProblemResource::class)))]
    #[OA\Response(response: 429, description: 'Too many attempts', content: new OA\JsonContent(ref: new Model(type: ProblemResource::class)))]
    public function password(#[MapRequestPayload] ChangePasswordRequest $payload, Request $request, UserPasswordHasherInterface $hasher, FreshAuthentication $freshAuthentication, WebSessionRegistry $sessions, BrowserRecognition $browsers, SecurityAlerts $alerts, AuditLogger $audit, #[CurrentUser] User $user): void
    {
        // an account with no password has nothing to check it against: a recent sign-in stands in for it
        if (!$user->hasPassword()) {
            $freshAuthentication->require();
        }
        $this->rateLimit->consume($this->passwordLimiter, (string) $user->getUserIdentifier());

        if ($user->hasPassword() && !$hasher->isPasswordValid($user, $payload->currentPassword)) {
            throw $this->violations->unprocessable('current_password', 'validator.password.incorrect');
        }

        $user->setPassword($hasher->hashPassword($user, $payload->password))->setPasswordChangedAt(new \DateTimeImmutable());
        $this->em->flush();
        // whoever knew the old password is signed out everywhere else, and their browser is new again
        $sessions->closeOthers($user, $sessions->current($request));
        $browsers->forget($user, $request);
        $audit->record(AuditAction::PASSWORD_CHANGED, $user);
        $alerts->passwordChanged($user);
    }

    #[Route('', name: 'delete', methods: ['DELETE'])]
    #[OA\Response(response: 204, description: 'The account and everything it owns are deleted, and the session is closed')]
    #[OA\Response(response: 409, description: '`last_admin`: the instance would be left without an administrator', content: new OA\JsonContent(ref: new Model(type: ProblemResource::class)))]
    #[OA\Response(response: 403, description: '`reauth_required`: the last sign-in with a password or a passkey is too old', content: new OA\JsonContent(ref: new Model(type: ProblemResource::class)))]
    #[OA\Response(response: 429, description: 'Too many attempts', content: new OA\JsonContent(ref: new Model(type: ProblemResource::class)))]
    // irreversible: a session left open on a shared machine, or a remember-me cookie, is not enough
    #[IsGranted(AuthenticatedVoter::IS_AUTHENTICATED_VERY_RECENTLY)]
    public function delete(
        #[MapRequestPayload] DeleteAccountRequest $payload,
        UserPasswordHasherInterface $hasher,
        Security $security,
        UserAdministration $administration,
        #[CurrentUser] User $user,
    ): Response {
        $this->rateLimit->consume($this->passwordLimiter, (string) $user->getUserIdentifier());

        if ($user->hasPassword() && !$hasher->isPasswordValid($user, $payload->password)) {
            throw $this->violations->unprocessable('password', 'validator.password.incorrect');
        }

        try {
            // the same path as a deletion from the administration: the ORM cascades reach the conversations, and through
            // them the files on disk (AttachmentFileCleaner, GeneratedMediaFileCleaner)
            $administration->delete($user, $user);
        } catch (UserAdministrationException $e) {
            throw new ApiProblemException(Response::HTTP_CONFLICT, $e->reason, $e->getMessage(), $e);
        }

        // the logout also clears the Mercure subscriber cookie (WebSessionListener::onLogout)
        $response = $security->logout(false) ?? new Response();
        $response->setStatusCode(Response::HTTP_NO_CONTENT);

        return $response;
    }

    #[Route('/usage', name: 'usage', methods: ['GET'])]
    #[OA\Response(response: 200, description: 'Token usage for the current period', content: new OA\JsonContent(ref: new Model(type: UsageResource::class)))]
    public function usage(TokenQuotaManager $quotaManager, #[CurrentUser] User $user): JsonResponse
    {
        $status = $quotaManager->getUsage($user);

        return $this->json(new UsageResource(
            $status->inputUsed,
            $status->inputQuota,
            $status->outputUsed,
            $status->outputQuota,
            $status->isExhausted,
            $status->resetDate->format(\DATE_ATOM),
        ));
    }

    #[Route('/usage/history', name: 'usage_history', methods: ['GET'])]
    #[OA\Parameter(name: 'months', in: 'query', description: 'how many months back, this one included (1 to 24)', schema: new OA\Schema(type: 'integer', default: 12))]
    #[OA\Response(response: 200, description: 'The account\'s own usage, by month, tier and model', content: new OA\JsonContent(ref: new Model(type: UsageHistoryResource::class)))]
    public function usageHistory(Request $request, UsageReport $report, #[CurrentUser] User $user): JsonResponse
    {
        return $this->json($report->history($user, max(1, min(24, $request->query->getInt('months', 12)))));
    }
}

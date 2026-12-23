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

namespace App\Controller\Api\Web\Admin;

use App\Api\Problem\ApiProblemException;
use App\Api\Resource\AdminUserCreatedResource;
use App\Api\Resource\AdminUserListResource;
use App\Api\Resource\AdminUserResource;
use App\Api\Resource\ProblemResource;
use App\Api\ViolationFactory;
use App\Dto\Web\AdminUserCreateRequest;
use App\Dto\Web\AdminUserUpdateRequest;
use App\Entity\User;
use App\Mailer\Mailer;
use App\Quota\TokenQuotaManager;
use App\User\UserAdministration;
use App\User\UserAdministrationException;
use App\User\UserChanges;
use App\User\UserDirectory;
use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\MapQueryParameter;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use SymfonyCasts\Bundle\ResetPassword\ResetPasswordHelperInterface;

/**
 * The accounts of the instance. ROLE_ADMIN comes from `access_control`, fresh credentials for
 * every write from AdminFreshAuthenticationListener.
 */
#[Route('/api/web/admin/users', name: 'api_web_admin_users_', defaults: ['_format' => 'json'])]
#[OA\Response(response: 403, description: '`forbidden`: not an administrator; `reauth_required` on a write: the last sign-in with a password or a passkey is too old', content: new OA\JsonContent(ref: new Model(type: ProblemResource::class)))]
final class UserController extends AbstractController
{
    public function __construct(
        private readonly UserAdministration $administration,
        private readonly UserDirectory $directory,
        private readonly ViolationFactory $violations,
    ) {
    }

    #[Route('', name: 'list', methods: ['GET'])]
    #[OA\Response(response: 200, description: 'The accounts with their token usage of the month', content: new OA\JsonContent(ref: new Model(type: AdminUserListResource::class)))]
    public function list(
        TokenQuotaManager $quota,
        #[MapQueryParameter] string $q = '',
        #[MapQueryParameter] string $status = 'all',
        #[MapQueryParameter] string $sort = 'recent',
    ): JsonResponse {
        return $this->json(new AdminUserListResource(
            $this->directory->list($q, $status, $sort),
            $quota->getResetDate()->format(\DATE_ATOM),
        ));
    }

    #[Route('', name: 'create', methods: ['POST'])]
    #[OA\Response(response: 201, description: 'The new account; its owner is e-mailed a link to choose a password', content: new OA\JsonContent(ref: new Model(type: AdminUserCreatedResource::class)))]
    public function create(
        #[MapRequestPayload] AdminUserCreateRequest $payload,
        ResetPasswordHelperInterface $resetPasswordHelper,
        Mailer $mailer,
        LoggerInterface $logger,
        #[CurrentUser] User $actor,
    ): JsonResponse {
        $user = $this->guarded(fn (): User => $this->administration->create(
            $payload->email,
            $payload->firstName,
            $payload->lastName,
            null,
            $payload->isAdmin,
            $payload->inputQuota,
            $payload->outputQuota,
            $actor,
        ));

        $emailSent = true;
        try {
            $mailer->sendWelcome($user, $resetPasswordHelper->generateResetToken($user));
        } catch (\Throwable $e) {
            // the account exists either way: the administrator is told, and can send a reset link later
            $emailSent = false;
            $logger->warning('The welcome e-mail of a new account could not be sent.', ['owner_id' => $user->getId(), 'exception' => $e]);
        }

        return $this->json(new AdminUserCreatedResource($this->directory->detail($user), $emailSent), Response::HTTP_CREATED);
    }

    #[Route('/{id}', name: 'show', requirements: ['id' => '\d+'], methods: ['GET'])]
    #[OA\Response(response: 200, description: 'The account', content: new OA\JsonContent(ref: new Model(type: AdminUserResource::class)))]
    public function show(User $user): JsonResponse
    {
        return $this->json($this->directory->detail($user));
    }

    #[Route('/{id}', name: 'update', requirements: ['id' => '\d+'], methods: ['PATCH'])]
    #[OA\Response(response: 200, description: 'The updated account. A new e-mail address or a new role closes its sessions', content: new OA\JsonContent(ref: new Model(type: AdminUserResource::class)))]
    #[OA\Response(response: 409, description: '`last_admin` or `self_action`', content: new OA\JsonContent(ref: new Model(type: ProblemResource::class)))]
    public function update(User $user, #[MapRequestPayload] AdminUserUpdateRequest $payload, #[CurrentUser] User $actor): JsonResponse
    {
        $this->guarded(function () use ($user, $payload, $actor): void {
            // the role first: a refusal must leave the rest untouched
            if (null !== $payload->isAdmin) {
                $this->administration->setAdmin($user, $payload->isAdmin, $actor); // @igor-ignore changes the account, the service keeps nothing
            }
            $changes = new UserChanges($payload->email, $payload->firstName, $payload->lastName, $payload->inputQuota, $payload->outputQuota);
            if (!$changes->isEmpty()) {
                $this->administration->update($user, $changes, $actor);
            }
        });

        return $this->json($this->directory->detail($user));
    }

    #[Route('/{id}/block', name: 'block', requirements: ['id' => '\d+'], methods: ['POST'])]
    #[OA\Response(response: 200, description: 'The account is blocked and its sessions are closed', content: new OA\JsonContent(ref: new Model(type: AdminUserResource::class)))]
    #[OA\Response(response: 409, description: '`last_admin` or `self_action`', content: new OA\JsonContent(ref: new Model(type: ProblemResource::class)))]
    public function block(User $user, #[CurrentUser] User $actor): JsonResponse
    {
        $this->guarded(fn () => $this->administration->block($user, $actor));

        return $this->json($this->directory->detail($user));
    }

    #[Route('/{id}/unblock', name: 'unblock', requirements: ['id' => '\d+'], methods: ['POST'])]
    #[OA\Response(response: 200, description: 'The account can sign in again', content: new OA\JsonContent(ref: new Model(type: AdminUserResource::class)))]
    public function unblock(User $user, #[CurrentUser] User $actor): JsonResponse
    {
        $this->administration->unblock($user, $actor);

        return $this->json($this->directory->detail($user));
    }

    #[Route('/{id}/reset-quota', name: 'reset_quota', requirements: ['id' => '\d+'], methods: ['POST'])]
    #[OA\Response(response: 200, description: 'The month starts again for this account', content: new OA\JsonContent(ref: new Model(type: AdminUserResource::class)))]
    public function resetQuota(User $user, #[CurrentUser] User $actor): JsonResponse
    {
        $this->administration->resetQuota($user, $actor);

        return $this->json($this->directory->detail($user));
    }

    #[Route('/{id}/totp', name: 'disable_totp', requirements: ['id' => '\d+'], methods: ['DELETE'])]
    #[OA\Response(response: 200, description: 'The authenticator app is removed; the account is told', content: new OA\JsonContent(ref: new Model(type: AdminUserResource::class)))]
    public function disableTotp(User $user, #[CurrentUser] User $actor): JsonResponse
    {
        $this->administration->disableTotp($user, $actor); // @igor-ignore changes the account, the service keeps nothing

        return $this->json($this->directory->detail($user));
    }

    #[Route('/{id}', name: 'delete', requirements: ['id' => '\d+'], methods: ['DELETE'])]
    #[OA\Response(response: 204, description: 'The account and everything it owns are deleted')]
    #[OA\Response(response: 409, description: '`last_admin`, or `self_action`: an administrator deletes its own account from its profile', content: new OA\JsonContent(ref: new Model(type: ProblemResource::class)))]
    public function delete(User $user, #[CurrentUser] User $actor): Response
    {
        if ($user->getId() === $actor->getId()) {
            // the profile asks for the password again and closes the session properly
            throw new ApiProblemException(Response::HTTP_CONFLICT, UserAdministrationException::SELF_ACTION, 'Delete your own account from your profile.');
        }

        $this->guarded(fn () => $this->administration->delete($user, $actor));

        return new Response(status: Response::HTTP_NO_CONTENT);
    }

    /**
     * @template T
     *
     * @param \Closure(): T $action
     *
     * @return T
     */
    private function guarded(\Closure $action): mixed
    {
        try {
            return $action();
        } catch (UserAdministrationException $e) {
            throw match ($e->reason) {
                UserAdministrationException::EMAIL_TAKEN => $this->violations->unprocessable('email', 'validator.email.taken'),
                UserAdministrationException::INVALID_EMAIL => $this->violations->unprocessable('email', 'validator.email.required'),
                default => new ApiProblemException(Response::HTTP_CONFLICT, $e->reason, $e->getMessage(), $e),
            };
        }
    }
}

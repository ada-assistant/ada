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
use App\Api\Resource\SetupResource;
use App\Dto\Web\SetupRequest;
use App\Enum\AuditOrigin;
use App\Security\SetupWindow;
use App\User\UserAdministration;
use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The first account, created from the browser. Public by nature: what guards it is the token of
 * App\Security\SetupWindow, and it is closed for good once any account exists. Signing in stays the
 * login page's: nothing here opens a session.
 */
#[Route('/api/web/setup', name: 'api_web_setup_', defaults: ['_format' => 'json'])]
final class SetupController extends AbstractController
{
    public function __construct(
        private readonly SetupWindow $window,
        private readonly TranslatorInterface $translator,
    ) {
    }

    #[Route('', name: 'show', methods: ['GET'])]
    #[OA\Response(response: 200, description: 'Whether the instance still waits for its first account', content: new OA\JsonContent(ref: new Model(type: SetupResource::class)))]
    public function show(): JsonResponse
    {
        return $this->json(new SetupResource($this->window->isOpen()));
    }

    #[Route('', name: 'create', methods: ['POST'])]
    #[OA\Response(response: 201, description: 'The first administrator is created; sign in next')]
    #[OA\Response(response: 403, description: '`setup_token_invalid`', content: new OA\JsonContent(ref: new Model(type: ProblemResource::class)))]
    #[OA\Response(response: 409, description: '`setup_closed`: the instance already has an account', content: new OA\JsonContent(ref: new Model(type: ProblemResource::class)))]
    #[OA\Response(response: 429, description: 'Too many attempts from this address', content: new OA\JsonContent(ref: new Model(type: ProblemResource::class)))]
    public function create(
        Request $request,
        #[MapRequestPayload] SetupRequest $payload,
        UserAdministration $administration,
        RateLimitGuard $rateLimit,
        #[Autowire(service: 'limiter.web_setup')] RateLimiterFactory $limiter,
        #[Autowire(service: 'app.chat_turn_lock_factory')] LockFactory $locks,
    ): Response {
        $rateLimit->consume($limiter, (string) $request->getClientIp());
        // before the token: a closed window says nothing about it
        $this->refuseWhenClosed();
        if (!$this->window->accepts($payload->token)) {
            throw new ApiProblemException(Response::HTTP_FORBIDDEN, 'setup_token_invalid', $this->translator->trans('setup.error.token'));
        }

        // two requests with the right token: the count is read again by whoever holds the lock
        $lock = $locks->createLock('setup', 30);
        $lock->acquire(true);
        try {
            $this->refuseWhenClosed();
            $administration->create($payload->email, $payload->firstName, $payload->lastName, $payload->password, admin: true, origin: AuditOrigin::WEB);
            $this->window->forgetToken();
        } finally {
            $lock->release();
        }

        return new Response(status: Response::HTTP_CREATED);
    }

    private function refuseWhenClosed(): void
    {
        if (!$this->window->isOpen()) {
            throw new ApiProblemException(Response::HTTP_CONFLICT, 'setup_closed', $this->translator->trans('setup.error.closed'));
        }
    }
}

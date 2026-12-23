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
use App\Api\Resource\ProblemResource;
use App\Api\Resource\WebSessionListResource;
use App\Audit\AuditLogger;
use App\Audit\AuditTarget;
use App\Entity\User;
use App\Entity\WebSession;
use App\Enum\AuditAction;
use App\Security\BrowserRecognition;
use App\Security\WebSessionRegistry;
use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Core\Authorization\Voter\AuthenticatedVoter;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * The browsers signed in to the account. The CLI's machines are DeviceController's.
 */
#[Route('/api/web/me/sessions', name: 'api_web_me_sessions_', defaults: ['_format' => 'json'])]
final class WebSessionController extends AbstractController
{
    public function __construct(
        private readonly WebSessionRegistry $registry,
        private readonly SecurityPresenter $presenter,
    ) {
    }

    #[Route('', name: 'list', methods: ['GET'])]
    #[OA\Response(response: 200, description: 'The browsers signed in to the account, most recently seen first', content: new OA\JsonContent(ref: new Model(type: WebSessionListResource::class)))]
    public function list(Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $current = $this->registry->current($request);

        return $this->json(new WebSessionListResource(array_map(
            fn (WebSession $session) => $this->presenter->webSession($session, $session === $current),
            $this->registry->liveFor($user),
        )));
    }

    #[Route('/{id}', name: 'delete', requirements: ['id' => '\d+'], methods: ['DELETE'])]
    #[IsGranted('OWNER', 'webSession')]
    #[OA\Response(response: 204, description: 'The session is closed: that browser is signed out on its next request')]
    #[OA\Response(response: 403, description: '`reauth_required`: the last sign-in with a password or a passkey is too old', content: new OA\JsonContent(ref: new Model(type: ProblemResource::class)))]
    // a hijacked session must not be able to sign the owner out of their own browsers
    #[IsGranted(AuthenticatedVoter::IS_AUTHENTICATED_VERY_RECENTLY)]
    public function delete(WebSession $webSession, AuditLogger $audit, #[CurrentUser] User $user): void
    {
        $target = new AuditTarget('session', $webSession->getId());
        $this->registry->close($webSession);
        $audit->record(AuditAction::SESSION_CLOSED, $user, target: $target);
    }

    #[Route('/revoke-others', name: 'revoke_others', methods: ['POST'])]
    #[OA\Response(response: 204, description: 'Every session but this one is closed')]
    #[OA\Response(response: 403, description: '`reauth_required`: the last sign-in with a password or a passkey is too old', content: new OA\JsonContent(ref: new Model(type: ProblemResource::class)))]
    #[IsGranted(AuthenticatedVoter::IS_AUTHENTICATED_VERY_RECENTLY)]
    public function revokeOthers(Request $request, AuditLogger $audit, BrowserRecognition $browsers, #[CurrentUser] User $user): void
    {
        $this->registry->closeOthers($user, $this->registry->current($request));
        $browsers->forget($user, $request);
        $audit->record(AuditAction::SESSIONS_CLOSED_OTHERS, $user);
    }
}

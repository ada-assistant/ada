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

use App\Api\Presenter\AuditPresenter;
use App\Api\Resource\AuditEventPageResource;
use App\Entity\User;
use App\Repository\AuditEventRepository;
use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpKernel\Attribute\MapQueryParameter;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

/**
 * The signed-in account's own lines of the audit journal.
 */
#[Route('/api/web/me/security-events', name: 'api_web_security_events_', defaults: ['_format' => 'json'])]
final class SecurityEventController extends AbstractController
{
    #[Route('', name: 'list', methods: ['GET'])]
    #[OA\Response(response: 200, description: 'What happened to the account, newest first; `before` is the id of the last line already shown', content: new OA\JsonContent(ref: new Model(type: AuditEventPageResource::class)))]
    public function list(
        AuditEventRepository $events,
        AuditPresenter $presenter,
        #[CurrentUser] User $user,
        #[MapQueryParameter(filter: \FILTER_VALIDATE_INT, options: ['min_range' => 1])] ?int $before = null,
    ): JsonResponse {
        return $this->json($presenter->ownPage($events->findSecurityPage($user, $before, AuditPresenter::OWN_PAGE_SIZE + 1), $user));
    }
}

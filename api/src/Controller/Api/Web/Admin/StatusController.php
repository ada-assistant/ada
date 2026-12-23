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

use App\Api\Presenter\StatusPresenter;
use App\Api\Problem\ApiProblemException;
use App\Api\Resource\AdminFailedMessageListResource;
use App\Api\Resource\AdminStatusResource;
use App\Api\Resource\ProblemResource;
use App\Audit\AuditLogger;
use App\Audit\AuditTarget;
use App\Entity\User;
use App\Enum\AuditAction;
use App\Messenger\FailedMessage;
use App\Messenger\FailedMessages;
use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

/**
 * The state of the instance and its failure queue. ROLE_ADMIN comes from `access_control`, fresh
 * credentials for a retry or a deletion from AdminFreshAuthenticationListener.
 */
#[Route('/api/web/admin', name: 'api_web_admin_', defaults: ['_format' => 'json'])]
#[OA\Response(response: 403, description: '`forbidden`: not an administrator; `reauth_required` on a write', content: new OA\JsonContent(ref: new Model(type: ProblemResource::class)))]
final class StatusController extends AbstractController
{
    public function __construct(
        private readonly FailedMessages $messages,
        private readonly AuditLogger $audit,
    ) {
    }

    #[Route('/status', name: 'status', methods: ['GET'])]
    #[OA\Response(response: 200, description: 'The checks, the workers, the queues and the recurring jobs', content: new OA\JsonContent(ref: new Model(type: AdminStatusResource::class)))]
    public function status(StatusPresenter $presenter): JsonResponse
    {
        return $this->json($presenter->status());
    }

    #[Route('/failed-messages', name: 'failed_messages', methods: ['GET'])]
    #[OA\Response(response: 200, description: 'The oldest failed messages, 200 at most, without their content', content: new OA\JsonContent(ref: new Model(type: AdminFailedMessageListResource::class)))]
    public function failedMessages(StatusPresenter $presenter): JsonResponse
    {
        return $this->json($presenter->failedMessages());
    }

    #[Route('/failed-messages/{id}/retry', name: 'failed_message_retry', requirements: ['id' => '\d+'], methods: ['POST'])]
    #[OA\Response(response: 204, description: 'Sent again to its own transport')]
    #[OA\Response(response: 404, description: 'No such failed message', content: new OA\JsonContent(ref: new Model(type: ProblemResource::class)))]
    #[OA\Response(response: 409, description: '`not_replayable`: this kind of message can only be deleted', content: new OA\JsonContent(ref: new Model(type: ProblemResource::class)))]
    public function retry(string $id, #[CurrentUser] User $actor): Response
    {
        $message = $this->messages->find($id) ?? throw $this->createNotFoundException();
        if (!$message->replayable) {
            throw new ApiProblemException(Response::HTTP_CONFLICT, 'not_replayable', 'This message cannot be sent again, only deleted.');
        }
        if (!$this->messages->retry($id)) {
            throw $this->createNotFoundException();
        }
        $this->journal(AuditAction::ADMIN_MESSAGE_RETRIED, $message, $actor);

        return new Response(status: Response::HTTP_NO_CONTENT);
    }

    #[Route('/failed-messages/{id}', name: 'failed_message_delete', requirements: ['id' => '\d+'], methods: ['DELETE'])]
    #[OA\Response(response: 204, description: 'Deleted')]
    #[OA\Response(response: 404, description: 'No such failed message', content: new OA\JsonContent(ref: new Model(type: ProblemResource::class)))]
    public function delete(string $id, #[CurrentUser] User $actor): Response
    {
        $message = $this->messages->find($id) ?? throw $this->createNotFoundException();
        if (!$this->messages->delete($id)) {
            throw $this->createNotFoundException();
        }
        $this->journal(AuditAction::ADMIN_MESSAGE_DELETED, $message, $actor);

        return new Response(status: Response::HTTP_NO_CONTENT);
    }

    private function journal(AuditAction $action, FailedMessage $message, User $actor): void
    {
        $this->audit->record($action, $actor, target: new AuditTarget('message', $message->id, $message->class), context: ['message' => $message->class]);
    }
}

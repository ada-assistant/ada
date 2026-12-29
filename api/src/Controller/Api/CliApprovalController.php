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

use App\Ai\ToolApprovalResolver;
use App\Api\Problem\ApiProblemException;
use App\Api\Resource\ApprovalDecisionResource;
use App\Api\Resource\ProblemResource;
use App\Cli\DeviceConversationGuard;
use App\Dto\CliApprovalDecisionRequest;
use App\Entity\Conversation;
use App\Entity\User;
use App\Enum\ApprovalStatus;
use App\Repository\ToolApprovalRequestRepository;
use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;
use Symfony\Bridge\Doctrine\Attribute\MapEntity;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Requirement\Requirement;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

/**
 * Delegates to App\Ai\ToolApprovalResolver — the exact decision
 * the web conversation API makes, with no logic duplicated.
 */
#[Route('/api/cli/conversations/{uuid}/approvals/{id}', name: 'api_cli_approval_decide', requirements: ['uuid' => Requirement::UUID, 'id' => Requirement::DIGITS], methods: ['POST'])]
final class CliApprovalController extends AbstractController
{
    public function __construct(
        private readonly DeviceConversationGuard $deviceGuard,
        private readonly ToolApprovalRequestRepository $toolApprovalRequestRepository,
        private readonly ToolApprovalResolver $resolver,
    ) {
    }

    #[OA\Response(response: 426, description: '`upgrade_required`: the CLI is older than ADA_CLI_MIN_VERSION', content: new OA\JsonContent(ref: new Model(type: ProblemResource::class)))]
    #[OA\Response(response: 200, description: 'The decision is recorded', content: new OA\JsonContent(ref: new Model(type: ApprovalDecisionResource::class)))]
    #[OA\Response(response: 403, description: 'The conversation is not linked to this device', content: new OA\JsonContent(ref: new Model(type: ProblemResource::class)))]
    #[OA\Response(response: 409, description: '`already_resolved`', content: new OA\JsonContent(ref: new Model(type: ProblemResource::class)))]
    #[OA\Response(response: 404, description: 'No matching approval request', content: new OA\JsonContent(ref: new Model(type: ProblemResource::class)))]
    public function __invoke(
        #[MapEntity(mapping: ['uuid' => 'uuid'])] Conversation $conversation,
        int $id,
        #[MapRequestPayload] CliApprovalDecisionRequest $payload,
        #[CurrentUser] User $user,
    ): Response {
        $this->deviceGuard->requireOwn($conversation);

        $request = $this->toolApprovalRequestRepository->find($id);
        if (null === $request || $request->getConversation() !== $conversation) {
            throw $this->createNotFoundException('No matching approval request.');
        }

        if (ApprovalStatus::PENDING !== $request->getStatus()) {
            throw new ApiProblemException(Response::HTTP_CONFLICT, 'already_resolved');
        }

        // the replayed turn runs the tools of the terminal that decided: its registry holds the approval
        $this->deviceGuard->bindToCurrentSession($conversation);

        $decided = 'approve' === $payload->decision
            ? $this->resolver->approve($request, $payload->remember, $user->getId())
            : $this->resolver->deny($request, $user->getId(), $payload->resubmit);
        if (!$decided) {
            throw new ApiProblemException(Response::HTTP_CONFLICT, 'already_resolved');
        }

        return $this->json(new ApprovalDecisionResource($request->getStatus()->value));
    }
}

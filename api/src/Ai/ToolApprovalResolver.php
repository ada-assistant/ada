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

namespace App\Ai;

use App\Ai\Event\ToolApprovalResolved;
use App\Entity\ToolApprovalRequest;
use App\Enum\ApprovalStatus;
use App\Mercure\ConversationEventPublisher;
use App\Tool\Support\ToolMetadataRegistry;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

/**
 * The approve/deny decision — sticky tools force a standing grant, the pending approval is removed
 * from the live bag, the turn resumes — shared by the web API and
 * `POST /api/cli/conversations/{uuid}/approvals/{id}`. Neither caller duplicates this logic; each
 * only resolves the request/owner and renders the JSON response.
 */
final readonly class ToolApprovalResolver
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private ToolMetadataRegistry $toolMetadataRegistry,
        private ConversationEventPublisher $streamPublisher,
        private MessageSubmitter $messageSubmitter,
        private LoggerInterface $logger,
        private EventDispatcherInterface $eventDispatcher,
    ) {
    }

    /**
     * @return bool false when the request was decided meanwhile (another tab, the terminal, a button of a messaging app): nothing is done twice
     */
    public function approve(ToolApprovalRequest $request, bool $remember, ?int $ownerId): bool
    {
        if (!$this->claim($request, ApprovalStatus::APPROVED)) {
            return false;
        }
        // sticky tools are remembered for the whole conversation so the user isn't re-asked each turn
        if ($this->toolMetadataRegistry->isStickyForConversation($request->getToolName())) {
            $remember = true;
        }
        $request->setRememberForConversation($remember);
        $this->entityManager->flush();

        $conversationId = $request->getConversation()?->getId();
        $requestId = $request->getId();

        $this->logger->info('Tool call approved by the user.', [
            'conversation_id' => $conversationId,
            'owner_id' => $ownerId,
            'tool' => $request->getToolName(),
            'remember_for_conversation' => $remember,
        ]);

        if (null !== $conversationId && null !== $requestId && null !== $ownerId) {
            $this->streamPublisher->removeToolApprovalRequest($ownerId, $conversationId, $requestId);
        }
        $this->resolved($request, true);

        if (null !== $conversationId) {
            $this->messageSubmitter->resubmitLastUserMessage($conversationId, $ownerId, $requestId);
        }

        return true;
    }

    /**
     * `$resubmit` re-runs the last user message so the model learns the call was declined in the same
     * exchange (the CLI's `-p`, which has nobody to ask again); the web leaves the turn over.
     */
    public function deny(ToolApprovalRequest $request, ?int $ownerId = null, bool $resubmit = false): bool
    {
        if (!$this->claim($request, ApprovalStatus::DENIED)) {
            return false;
        }
        $this->entityManager->flush();

        $conversationId = $request->getConversation()?->getId();

        $this->logger->info('Tool call denied by the user.', [
            'conversation_id' => $conversationId,
            'owner_id' => $ownerId,
            'tool' => $request->getToolName(),
            'resubmit' => $resubmit,
        ]);
        $this->resolved($request, false);

        if (!$resubmit || null === $conversationId) {
            return true;
        }

        $requestId = $request->getId();
        if (null !== $requestId && null !== $ownerId) {
            $this->streamPublisher->removeToolApprovalRequest($ownerId, $conversationId, $requestId);
        }

        $this->messageSubmitter->resubmitLastUserMessage($conversationId, $ownerId, $requestId);

        return true;
    }

    // the check of the callers reads, then acts: two decisions at once would both pass it and resume the turn twice
    private function claim(ToolApprovalRequest $request, ApprovalStatus $status): bool
    {
        $changed = $this->entityManager
            ->createQuery(\sprintf('UPDATE %s r SET r.status = :status WHERE r.id = :id AND r.status = :pending', ToolApprovalRequest::class))
            ->execute(['status' => $status, 'id' => $request->getId(), 'pending' => ApprovalStatus::PENDING]);

        if (1 !== $changed) {
            $this->entityManager->refresh($request);

            return false;
        }

        $request->setStatus($status);

        return true;
    }

    private function resolved(ToolApprovalRequest $request, bool $approved): void
    {
        $requestId = $request->getId();
        $conversationId = $request->getConversation()?->getId();
        if (null !== $requestId && null !== $conversationId) {
            $this->eventDispatcher->dispatch(new ToolApprovalResolved($requestId, $conversationId, $approved));
        }
    }
}

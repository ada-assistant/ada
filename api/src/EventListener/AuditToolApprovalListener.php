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

namespace App\EventListener;

use App\Ai\Event\ToolApprovalResolved;
use App\Audit\AuditLogger;
use App\Audit\AuditTarget;
use App\Entity\ToolApprovalRequest;
use App\Enum\AuditAction;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;

/**
 * Who allowed an act, wherever they answered. The arguments of the call are never read.
 */
final readonly class AuditToolApprovalListener
{
    public function __construct(
        private AuditLogger $audit,
        private EntityManagerInterface $em,
        private LoggerInterface $logger,
    ) {
    }

    #[AsEventListener]
    public function __invoke(ToolApprovalResolved $event): void
    {
        try {
            $request = $this->em->find(ToolApprovalRequest::class, $event->approvalId);
            if (null === $request) {
                return;
            }

            // only the owner of a conversation answers for it
            $this->audit->record(
                $event->approved ? AuditAction::TOOL_APPROVED : AuditAction::TOOL_DENIED,
                $request->getConversation()?->getOwner(),
                target: new AuditTarget('tool_approval', $event->approvalId, $request->getToolLabel()),
                context: ['tool' => $request->getToolName(), 'conversation_id' => $event->conversationId, 'remember' => $request->isRememberForConversation()],
            );
        } catch (\Throwable $e) {
            $this->logger->error('A tool approval could not be audited.', ['conversation_id' => $event->conversationId, 'exception' => $e]);
        }
    }
}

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

namespace App\Channel;

use App\Ai\ToolApprovalResolver;
use App\Entity\ToolApprovalRequest;
use App\Enum\ApprovalStatus;
use App\Repository\ChannelAccountRepository;
use App\Repository\ToolApprovalRequestRepository;
use Psr\Log\LoggerInterface;

/**
 * The click of an approval button. It decides only when the value is one Ada issued, the question
 * is still open, it was asked on this platform, and the person clicking is the owner of the conversation.
 */
final readonly class ApprovalClick
{
    public function __construct(
        private ApprovalButtonToken $tokens,
        private ToolApprovalRequestRepository $approvals,
        private ChannelAccountRepository $accounts,
        private ToolApprovalResolver $resolver,
        private LoggerInterface $logger,
    ) {
    }

    public function handle(InboundEvent $event): void
    {
        $decision = $this->tokens->read((string) $event->actionData);
        $approval = null === $decision ? null : $this->approvals->find($decision['approvalId']);
        if (null === $decision || !$approval instanceof ToolApprovalRequest) {
            $this->logger->warning('A button click carried no approval Ada issued; ignored.', ['channel' => $event->channel]);

            return;
        }

        $conversation = $approval->getConversation();
        $owner = $conversation?->getOwner();
        $clicker = $this->accounts->findOneByExternal($event->channel, $event->user->id)?->getUser();
        if (null === $conversation || null === $owner || $clicker !== $owner || $conversation->getChannel() !== $event->channel) {
            $this->logger->warning('Someone other than the owner clicked an approval button; ignored.', [
                'channel' => $event->channel,
                'conversation_id' => $conversation?->getId(),
            ]);

            return;
        }

        // answered meanwhile, here or in the web app
        if (ApprovalStatus::PENDING !== $approval->getStatus()) {
            return;
        }

        if ($decision['allow']) {
            $this->resolver->approve($approval, false, $owner->getId());
        } else {
            $this->resolver->deny($approval, $owner->getId());
        }
    }
}

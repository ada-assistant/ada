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

namespace App\Repository;

use App\Entity\Conversation;
use App\Entity\ToolApprovalRequest;
use App\Enum\ApprovalStatus;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<ToolApprovalRequest>
 */
class ToolApprovalRequestRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, ToolApprovalRequest::class);
    }

    /**
     * @return list<ToolApprovalRequest>
     */
    public function findPendingByConversation(Conversation $conversation): array
    {
        return $this->createQueryBuilder('r')
            ->where('r.conversation = :conversation')
            ->andWhere('r.status = :status')
            ->setParameter('conversation', $conversation)
            ->setParameter('status', ApprovalStatus::PENDING)
            ->orderBy('r.createdAt', \SortDirection::Ascending)
            ->getQuery()
            ->getResult();
    }

    public function findPending(Conversation $conversation, string $toolName): ?ToolApprovalRequest
    {
        return $this->createQueryBuilder('r')
            ->where('r.conversation = :conversation')
            ->andWhere('r.toolName = :toolName')
            ->andWhere('r.status = :status')
            ->setParameter('conversation', $conversation)
            ->setParameter('toolName', $toolName)
            ->setParameter('status', ApprovalStatus::PENDING)
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();
    }

    /** active = a standing grant (rememberForConversation) or an unconsumed one-time approval */
    public function findActiveApproval(Conversation $conversation, string $toolName): ?ToolApprovalRequest
    {
        return $this->createQueryBuilder('r')
            ->where('r.conversation = :conversation')
            ->andWhere('r.toolName = :toolName')
            ->andWhere('r.status = :status')
            ->andWhere('r.rememberForConversation = true OR r.consumed = false')
            ->setParameter('conversation', $conversation)
            ->setParameter('toolName', $toolName)
            ->setParameter('status', ApprovalStatus::APPROVED)
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();
    }

    /**
     * A refusal is final for the call the user saw, not for the tool: the caller compares the
     * arguments, so a different call of the same tool is asked again.
     *
     * @return list<ToolApprovalRequest>
     */
    public function findDenied(Conversation $conversation, string $toolName): array
    {
        /** @var list<ToolApprovalRequest> $denied */
        $denied = $this->createQueryBuilder('r')
            ->where('r.conversation = :conversation')
            ->andWhere('r.toolName = :toolName')
            ->andWhere('r.status = :status')
            ->setParameter('conversation', $conversation)
            ->setParameter('toolName', $toolName)
            ->setParameter('status', ApprovalStatus::DENIED)
            ->orderBy('r.createdAt', \SortDirection::Descending)
            ->getQuery()
            ->getResult();

        return $denied;
    }
}

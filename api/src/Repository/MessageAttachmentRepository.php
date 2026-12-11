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

use App\Entity\ChatMessage;
use App\Entity\MessageAttachment;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<MessageAttachment>
 */
class MessageAttachmentRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, MessageAttachment::class);
    }

    /**
     * One query for a whole window of messages, in upload order.
     *
     * @param list<ChatMessage> $messages
     *
     * @return array<int, list<MessageAttachment>> by chat message id
     */
    public function findByMessages(array $messages): array
    {
        if ([] === $messages) {
            return [];
        }

        /** @var list<MessageAttachment> $rows */
        $rows = $this->createQueryBuilder('a')
            ->andWhere('a.message IN (:messages)')
            ->setParameter('messages', $messages)
            ->orderBy('a.id', \SortDirection::Ascending)
            ->getQuery()
            ->getResult();

        $byMessage = [];
        foreach ($rows as $row) {
            $byMessage[$row->getMessage()?->getId() ?? 0][] = $row;
        }

        return $byMessage;
    }
}

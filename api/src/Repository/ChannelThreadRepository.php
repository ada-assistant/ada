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

use App\Entity\ChannelThread;
use App\Entity\Conversation;
use App\Enum\ConversationSurface;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<ChannelThread>
 */
class ChannelThreadRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, ChannelThread::class);
    }

    // the latest generation, open or closed: a closed one says the next message opens the following generation
    public function findLatest(string $channel, string $threadKey): ?ChannelThread
    {
        return $this->findOneBy(['channel' => $channel, 'threadKey' => $threadKey], ['generation' => 'DESC']);
    }

    /**
     * The keys of the direct threads of a platform, the most recently used first.
     *
     * @return list<string>
     */
    public function findRecentDirectKeys(string $channel, int $limit): array
    {
        /** @var list<string> $keys */
        $keys = $this->createQueryBuilder('t')
            ->select('t.threadKey')
            ->join('t.conversation', 'c')
            ->andWhere('t.channel = :channel')
            ->andWhere('c.surface = :surface')
            ->andWhere('c.lastActivityAt IS NOT NULL')
            ->setParameter('channel', $channel)
            ->setParameter('surface', ConversationSurface::DIRECT)
            ->orderBy('c.lastActivityAt', 'DESC')
            ->setMaxResults($limit)
            ->getQuery()
            ->getSingleColumnResult();

        return $keys;
    }

    public function findOneByConversation(Conversation $conversation): ?ChannelThread
    {
        return $this->findOneBy(['conversation' => $conversation]);
    }
}

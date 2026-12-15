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

    public function findOneByConversation(Conversation $conversation): ?ChannelThread
    {
        return $this->findOneBy(['conversation' => $conversation]);
    }
}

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

use App\Entity\ChannelAccount;
use App\Entity\User;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<ChannelAccount>
 */
class ChannelAccountRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, ChannelAccount::class);
    }

    public function findOneByExternal(string $channel, string $externalUserId): ?ChannelAccount
    {
        return $this->findOneBy(['channel' => $channel, 'externalUserId' => $externalUserId]);
    }

    /**
     * @return list<ChannelAccount>
     */
    public function findNotified(User $user): array
    {
        return $this->findBy(['user' => $user, 'notifications' => true], ['id' => 'ASC']);
    }

    public function isLinked(User $user, string $channel): bool
    {
        return $this->count(['user' => $user, 'channel' => $channel]) > 0;
    }
}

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

use App\Entity\GeneratedMedia;
use App\Entity\User;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<GeneratedMedia>
 */
class GeneratedMediaRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, GeneratedMedia::class);
    }

    /**
     * What the owner's library lists: everything but what a temporary conversation made.
     *
     * @return list<GeneratedMedia>
     */
    public function findLibrary(User $owner, int $limit): array
    {
        return $this->createQueryBuilder('m')
            ->andWhere('m.owner = :owner')->setParameter('owner', $owner)
            ->andWhere('m.temporary = false')
            ->orderBy('m.createdAt', 'DESC')
            ->addOrderBy('m.id', 'DESC')
            ->setMaxResults($limit)
            ->getQuery()
            ->getResult();
    }
}

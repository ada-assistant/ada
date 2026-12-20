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

use App\Entity\Artifact;
use App\Entity\ArtifactVersion;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<ArtifactVersion>
 */
class ArtifactVersionRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, ArtifactVersion::class);
    }

    public function findVersion(Artifact $artifact, ?int $number = null): ?ArtifactVersion
    {
        return $this->findOneBy(['artifact' => $artifact, 'number' => $number ?? $artifact->getCurrentVersion()]);
    }

    /**
     * Every version without its content, newest first.
     *
     * @return list<array{number: int, author: \App\Enum\ArtifactAuthor, byteSize: int, createdAt: \DateTimeImmutable}>
     */
    public function summaries(Artifact $artifact): array
    {
        return $this->createQueryBuilder('v')
            ->select('v.number, v.author, v.byteSize, v.createdAt')
            ->andWhere('v.artifact = :artifact')->setParameter('artifact', $artifact)
            ->orderBy('v.number', 'DESC')
            ->getQuery()
            ->getArrayResult();
    }

    /**
     * The versions past the newest $keep, oldest first.
     *
     * @return list<ArtifactVersion>
     */
    public function findBeyond(Artifact $artifact, int $keep): array
    {
        return $this->createQueryBuilder('v')
            ->andWhere('v.artifact = :artifact')->setParameter('artifact', $artifact)
            ->andWhere('v.number <= :limit')->setParameter('limit', $artifact->getCurrentVersion() - $keep)
            ->orderBy('v.number', 'ASC')
            ->getQuery()
            ->getResult();
    }
}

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
use App\Entity\Conversation;
use App\Entity\GeneratedMedia;
use App\Entity\User;
use App\Enum\PrivacyLevel;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\ORM\QueryBuilder;
use Doctrine\Persistence\ManagerRegistry;
use Symfony\Component\Uid\Uuid;

/**
 * @extends ServiceEntityRepository<Artifact>
 */
class ArtifactRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Artifact::class);
    }

    /**
     * The owner's artifact a reader of these levels may see; one it may not see is not found.
     *
     * @param non-empty-list<PrivacyLevel> $levels
     */
    public function findReadable(User $owner, string $uuid, array $levels, ?Conversation $within = null): ?Artifact
    {
        if (!Uuid::isValid($uuid)) {
            return null;
        }

        return $this->readable($owner, $levels, $within)
            ->andWhere('a.uuid = :uuid')->setParameter('uuid', Uuid::fromString($uuid), 'uuid')
            ->getQuery()
            ->getOneOrNullResult();
    }

    /**
     * @param non-empty-list<PrivacyLevel> $levels
     *
     * @return list<Artifact>
     */
    public function searchReadable(User $owner, array $levels, string $query, int $limit, ?Conversation $within = null): array
    {
        $qb = $this->readable($owner, $levels, $within)
            ->orderBy('a.updatedAt', 'DESC')
            ->addOrderBy('a.id', 'DESC')
            ->setMaxResults($limit);

        if ('' !== $query) {
            $qb->andWhere("LOWER(a.title) LIKE :query ESCAPE '!'")->setParameter('query', '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], mb_strtolower($query)).'%');
        }

        return $qb->getQuery()->getResult();
    }

    /**
     * A temporary conversation sees its own artifacts and no other; every other reader sees none of those.
     *
     * @param non-empty-list<PrivacyLevel> $levels
     */
    private function readable(User $owner, array $levels, ?Conversation $within): QueryBuilder
    {
        $qb = $this->createQueryBuilder('a')
            ->andWhere('a.owner = :owner')->setParameter('owner', $owner)
            ->andWhere('a.privacy IN (:levels)')->setParameter('levels', $levels);

        return null === $within
            ? $qb->andWhere('a.temporary = false')
            : $qb->andWhere('a.conversation = :within')->setParameter('within', $within);
    }

    /**
     * What a temporary conversation made goes with it. Bulk deletes are fine here: an artifact has no file on disk.
     */
    public function purgeTemporaryOf(Conversation $conversation): void
    {
        if (!$conversation->isTemporary()) {
            return;
        }

        $em = $this->getEntityManager();
        $em->createQuery('DELETE FROM '.ArtifactVersion::class.' v WHERE v.artifact IN (SELECT a.id FROM '.Artifact::class.' a WHERE a.conversation = :conversation AND a.temporary = true)')
            ->setParameter('conversation', $conversation)->execute();
        $em->createQuery('DELETE FROM '.Artifact::class.' a WHERE a.conversation = :conversation AND a.temporary = true')
            ->setParameter('conversation', $conversation)->execute();
    }

    // what the storage quota counts: every kept version, and the files the assistant generated
    public function storageUsed(User $owner): int
    {
        $artifacts = (int) $this->createQueryBuilder('a')
            ->select('COALESCE(SUM(a.byteSize), 0)')
            ->andWhere('a.owner = :owner')->setParameter('owner', $owner)
            ->getQuery()->getSingleScalarResult();

        $media = (int) $this->getEntityManager()->createQueryBuilder()
            ->select('COALESCE(SUM(m.byteSize), 0)')
            ->from(GeneratedMedia::class, 'm')
            ->andWhere('m.owner = :owner')->setParameter('owner', $owner)
            ->getQuery()->getSingleScalarResult();

        return $artifacts + $media;
    }
}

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

use App\Doctrine\LikePattern;
use App\Entity\Artifact;
use App\Entity\ArtifactVersion;
use App\Entity\Conversation;
use App\Entity\Project;
use App\Entity\User;
use App\Enum\ArtifactType;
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
            $qb->andWhere("LOWER(a.title) LIKE :query ESCAPE '!'")->setParameter('query', LikePattern::contains($query));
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
     * What a temporary conversation made goes with it. Bulk deletes are fine here: only an imported document has a
     * file on disk or passages, and none is ever temporary.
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

    /**
     * What the owner's library lists: everything but what a temporary conversation made.
     *
     * @return list<Artifact>
     */
    public function findLibrary(User $owner, int $limit): array
    {
        return $this->createQueryBuilder('a')
            ->andWhere('a.owner = :owner')->setParameter('owner', $owner)
            ->andWhere('a.temporary = false')
            ->orderBy('a.updatedAt', 'DESC')
            ->addOrderBy('a.id', 'DESC')
            ->setMaxResults($limit)
            ->getQuery()
            ->getResult();
    }

    /**
     * The documents imported into a project.
     *
     * @return list<Artifact>
     */
    public function findUploads(Project $project): array
    {
        return $this->createQueryBuilder('a')
            ->andWhere('a.project = :project')->setParameter('project', $project)
            ->andWhere('a.type = :type')->setParameter('type', ArtifactType::UPLOAD)
            ->orderBy('a.updatedAt', 'DESC')
            ->addOrderBy('a.id', 'DESC')
            ->setMaxResults(500)
            ->getQuery()
            ->getResult();
    }

    /**
     * Every document an account imported: the files to delete once the account is gone.
     *
     * @return list<Artifact>
     */
    public function findUploadsOf(User $owner): array
    {
        return $this->createQueryBuilder('a')
            ->andWhere('a.owner = :owner')->setParameter('owner', $owner)
            ->andWhere('a.type = :type')->setParameter('type', ArtifactType::UPLOAD)
            ->getQuery()
            ->getResult();
    }

    /**
     * The artifacts of a conversation the user changed by hand since the assistant last wrote them, among
     * those a reader of these levels may see.
     *
     * @param non-empty-list<PrivacyLevel> $levels
     *
     * @return list<Artifact>
     */
    public function findUserEdited(int $conversationId, array $levels): array
    {
        return $this->createQueryBuilder('a')
            ->andWhere('IDENTITY(a.conversation) = :conversation')->setParameter('conversation', $conversationId)
            ->andWhere('a.privacy IN (:levels)')->setParameter('levels', $levels)
            ->andWhere('a.userEditPending = true')
            ->orderBy('a.id', 'ASC')
            ->getQuery()
            ->getResult();
    }
}

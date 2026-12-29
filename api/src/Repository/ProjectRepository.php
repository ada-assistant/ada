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
use App\Entity\Project;
use App\Entity\User;
use App\Enum\ConversationType;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\ORM\Query\Expr\Join;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<Project>
 */
class ProjectRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Project::class);
    }

    /**
     * @return list<Project>
     */
    public function findByOwner(User $owner): array
    {
        return $this->createQueryBuilder('p')
            ->andWhere('p.owner = :owner')
            ->setParameter('owner', $owner)
            ->orderBy('p.updatedAt', \SortDirection::Descending)
            ->getQuery()
            ->getResult();
    }

    /**
     * Name or description match, for the command palette. Same escaping rules as
     * ConversationRepository::searchByOwner() — see the comment there.
     *
     * @return list<Project>
     */
    public function searchByOwner(User $owner, string $query, int $limit): array
    {
        return $this->createQueryBuilder('p')
            ->andWhere('p.owner = :owner')
            ->andWhere("LOWER(p.name) LIKE :q ESCAPE '!' OR LOWER(p.description) LIKE :q ESCAPE '!'")
            ->setParameter('owner', $owner)
            ->setParameter('q', LikePattern::contains(trim($query)))
            ->orderBy('p.updatedAt', \SortDirection::Descending)
            ->setMaxResults($limit)
            ->getQuery()
            ->getResult();
    }

    /**
     * The listing needs a conversation count and a last-activity date per project, which a plain
     * findByOwner() would only get through one query per row.
     *
     * @param 'recent'|'name' $sort
     *
     * @return list<array{project: Project, conversationCount: int, lastActivityAt: ?\DateTimeImmutable}>
     */
    public function findByOwnerWithActivity(User $owner, string $sort = 'recent'): array
    {
        $qb = $this->createQueryBuilder('p')
            // the same CHAT-only scope ConversationRepository::findByProject() applies
            ->leftJoin('p.conversations', 'c', Join::WITH, 'c.type = :type AND '.ConversationRepository::ON_WEB)
            ->addSelect('COUNT(c.id) AS conversationCount', 'MAX(c.lastActivityAt) AS lastActivityAt')
            ->andWhere('p.owner = :owner')
            ->groupBy('p.id')
            ->setParameter('owner', $owner)
            ->setParameter('type', ConversationType::CHAT);

        if ('name' === $sort) {
            $qb->orderBy('p.name', \SortDirection::Ascending);
        } else {
            // a project with no conversation yet falls back to its own timestamp rather than
            // sinking below every other one. HIDDEN alias because DQL's ORDER BY takes a path or a
            // result variable, not an arbitrary expression.
            $qb->addSelect('COALESCE(MAX(c.lastActivityAt), p.updatedAt) AS HIDDEN lastActivitySort')
                ->orderBy('lastActivitySort', \SortDirection::Descending);
        }

        return array_map(
            static fn (array $row): array => [
                'project' => $row[0],
                'conversationCount' => (int) $row['conversationCount'],
                // Doctrine hands aggregates back as raw scalars, never as mapped DateTime objects
                'lastActivityAt' => null !== $row['lastActivityAt']
                    ? new \DateTimeImmutable((string) $row['lastActivityAt'])
                    : null,
            ],
            $qb->getQuery()->getResult(),
        );
    }

    public function findOneByIdAndOwner(int $id, User $owner): ?Project
    {
        return $this->createQueryBuilder('p')
            ->andWhere('p.id = :id')
            ->andWhere('p.owner = :owner')
            ->setParameter('id', $id)
            ->setParameter('owner', $owner)
            ->getQuery()
            ->getOneOrNullResult();
    }
}

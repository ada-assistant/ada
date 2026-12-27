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
use App\Entity\ArtifactPassage;
use App\Entity\Project;
use App\Entity\User;
use App\Enum\PrivacyLevel;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<ArtifactPassage>
 */
class ArtifactPassageRepository extends ServiceEntityRepository
{
    private const int MAX_WORDS = 12;

    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, ArtifactPassage::class);
    }

    /**
     * The passages of the owner's library that hold the most of these words, among the artifacts a reader of
     * these levels may see. Any word is enough to be found, and a word is matched from its start ("contract"
     * finds "contracts"): the ranking, not the filter, is what brings the best passage first.
     *
     * @param non-empty-list<PrivacyLevel> $levels
     * @param Project|null                 $first  the project whose artifacts come before the others
     *
     * @return list<ArtifactPassage> the best first
     */
    public function search(User $owner, array $levels, string $query, ?Project $first, int $limit): array
    {
        $words = self::words($query);
        if ([] === $words) {
            return [];
        }

        $connection = $this->getEntityManager()->getConnection();
        $params = [
            'owner' => $owner->getId(),
            'levels' => array_map(static fn (PrivacyLevel $level): string => $level->value, $levels),
            'project' => $first?->getId() ?? 0,
        ];
        $types = ['levels' => ArrayParameterType::STRING];

        if ($connection->getDatabasePlatform() instanceof PostgreSQLPlatform) {
            // letters and digits only, so nothing a word holds can be read as an operator of the query
            $params['query'] = implode(' | ', array_map(static fn (string $word): string => $word.':*', $words));
            $match = "to_tsvector('simple', p.content) @@ to_tsquery('simple', :query)";
            $rank = "ts_rank_cd(to_tsvector('simple', p.content), to_tsquery('simple', :query))";
        } else {
            $match = [];
            $rank = [];
            foreach ($words as $i => $word) {
                $params['w'.$i] = LikePattern::contains($word);
                $match[] = \sprintf("LOWER(p.content) LIKE :w%d ESCAPE '!'", $i);
                $rank[] = \sprintf("(CASE WHEN LOWER(p.content) LIKE :w%d ESCAPE '!' THEN 1 ELSE 0 END)", $i);
            }
            $match = '('.implode(' OR ', $match).')';
            $rank = implode(' + ', $rank);
        }

        $ids = $connection->fetchFirstColumn(\sprintf(<<<'SQL'
            SELECT p.id
            FROM artifact_passage p
            INNER JOIN artifact a ON a.id = p.artifact_id
            WHERE a.owner_id = :owner AND a.privacy IN (:levels) AND a.temporary = false AND %s
            ORDER BY (CASE WHEN a.project_id = :project THEN 0 ELSE 1 END), %s DESC, a.updated_at DESC, p.position ASC
            LIMIT %d
            SQL, $match, $rank, max(1, $limit)), $params, $types);

        $found = [];
        foreach ($this->createQueryBuilder('p')->addSelect('a')->innerJoin('p.artifact', 'a')->andWhere('p.id IN (:ids)')->setParameter('ids', $ids)->getQuery()->getResult() as $passage) {
            $found[$passage->getId()] = $passage;
        }

        return array_values(array_filter(array_map(static fn (mixed $id): ?ArtifactPassage => $found[(int) $id] ?? null, $ids)));
    }

    /**
     * @return list<string>
     */
    public static function words(string $query): array
    {
        preg_match_all('/[\p{L}\p{N}]{2,}/u', mb_strtolower($query), $matches);

        return \array_slice(array_values(array_unique($matches[0])), 0, self::MAX_WORDS);
    }
}

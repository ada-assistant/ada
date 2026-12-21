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

namespace App\Artifact;

use App\Entity\Artifact;
use App\Entity\GeneratedMedia;
use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * The storage space of one user: every kept version of their artifacts, plus the files and media the
 * assistant generated for them. What they attach to a message is theirs and is not counted.
 */
final readonly class StorageQuota
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        #[Autowire('%env(int:ada:ADA_STORAGE_MAX_MB)%')]
        private int $maxMb = 500,
    ) {
    }

    public function limit(): int
    {
        return $this->maxMb * 1024 * 1024;
    }

    public function megabytes(): int
    {
        return $this->maxMb;
    }

    public function used(User $owner): int
    {
        $sum = fn (string $entity): int => (int) $this->entityManager->createQueryBuilder()
            ->select('COALESCE(SUM(e.byteSize), 0)')
            ->from($entity, 'e')
            ->andWhere('e.owner = :owner')->setParameter('owner', $owner)
            ->getQuery()->getSingleScalarResult();

        return $sum(Artifact::class) + $sum(GeneratedMedia::class);
    }

    public function hasRoomFor(User $owner, int $bytes): bool
    {
        return $this->used($owner) + $bytes <= $this->limit();
    }
}

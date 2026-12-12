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

namespace App\Memory;

use App\Entity\Memory;
use App\Entity\MemoryFact;
use App\Entity\MemoryFactArchive;
use App\Entity\MemoryTheme;
use App\Enum\ArchiveReason;
use Doctrine\ORM\EntityManagerInterface;

/**
 * The one way the machine removes a fact from a theme: it goes to the archive in the same flush, so a
 * wrong merge can be undone for a while. A fact the user deletes does not pass here.
 *
 * Does not flush: the caller controls the transaction.
 */
final readonly class FactArchiver
{
    private const int MAX_REPLACED_BY_CHARS = 1000;

    public function __construct(private EntityManagerInterface $entityManager)
    {
    }

    public function archive(MemoryFact $fact, ArchiveReason $reason, ?string $replacedBy = null): void
    {
        $theme = $fact->getTheme();
        $owner = $theme?->getOwner();

        if (null !== $theme && null !== $owner) {
            $this->entityManager->persist(new MemoryFactArchive(
                $owner,
                (string) $theme->getName(),
                (string) $fact->getContent(),
                $fact->getPrivacy(),
                $fact->getObservedAt(),
                $reason,
                null === $replacedBy ? null : mb_substr($replacedBy, 0, self::MAX_REPLACED_BY_CHARS),
            ));
        }

        $theme?->removeFact($fact);
        $this->entityManager->remove($fact);
    }

    /**
     * An inbox row the model judged redundant never became a fact; it is archived all the same, since
     * the judgement may be wrong. The caller deletes the row.
     */
    public function archiveInbox(Memory $memory, MemoryTheme $theme, ArchiveReason $reason, ?string $replacedBy = null): void
    {
        $owner = $theme->getOwner();

        if (null === $owner) {
            return;
        }

        $this->entityManager->persist(new MemoryFactArchive(
            $owner,
            (string) $theme->getName(),
            (string) $memory->getContent(),
            $memory->getPrivacy(),
            $memory->getObservedAt(),
            $reason,
            null === $replacedBy ? null : mb_substr($replacedBy, 0, self::MAX_REPLACED_BY_CHARS),
        ));
    }
}

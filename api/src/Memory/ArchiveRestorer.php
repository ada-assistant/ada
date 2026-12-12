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

use App\Entity\MemoryFact;
use App\Entity\MemoryFactArchive;
use App\Entity\MemoryTheme;
use App\Entity\User;
use App\Enum\PrivacyLevel;
use App\Repository\MemoryThemeRepository;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Puts an archived fact back. It returns to the theme it left, at the level it had; when that theme
 * is gone it waits in "Other" as PRIVATE, since nobody chose to publish it there.
 *
 * Does not flush: the caller controls the transaction.
 */
final readonly class ArchiveRestorer
{
    public function __construct(
        private MemoryThemeRepository $themeRepository,
        private CatchAllThemeFactory $catchAll,
        private EntityManagerInterface $entityManager,
    ) {
    }

    public function restore(MemoryFactArchive $archived): MemoryTheme
    {
        $owner = $archived->getOwner() ?? throw new \LogicException('An archived fact has an owner.');
        $theme = $this->themeRepository->findOneByOwnerAndName($owner, $archived->getThemeName());
        $level = $archived->getPrivacy();

        if (null === $theme) {
            $theme = $this->existingCatchAll($owner) ?? $this->catchAll->create($owner);
            $level = PrivacyLevel::PRIVATE;
        }

        $theme->addFact(
            (new MemoryFact())
                ->setContent($archived->getContent())
                ->setPrivacy($level)
                ->setTopic(mb_substr($archived->getThemeName(), 0, 100))
                ->setObservedAt($archived->getObservedAt()),
        );
        $theme->factsChanged();
        $this->entityManager->remove($archived);

        return $theme;
    }

    private function existingCatchAll(User $owner): ?MemoryTheme
    {
        foreach ($this->themeRepository->findByOwner($owner) as $theme) {
            if ($theme->isCatchAll()) {
                return $theme;
            }
        }

        return null;
    }
}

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

namespace App\Api\Presenter;

use App\Api\Resource\MemoryArchiveResource;
use App\Api\Resource\MemoryFactResource;
use App\Api\Resource\MemoryThemeResource;
use App\Entity\MemoryFact;
use App\Entity\MemoryFactArchive;
use App\Entity\MemoryTheme;
use App\Enum\PrivacyLevel;
use App\Memory\MemoryFiler;

final readonly class MemoryPresenter
{
    public function theme(MemoryTheme $theme, int $archived = 0): MemoryThemeResource
    {
        return new MemoryThemeResource(
            $theme->getId(),
            (string) $theme->getName(),
            $theme->getSummary(),
            $theme->getContentUpdatedAt()?->format(\DATE_ATOM),
            $theme->isCatchAll(),
            MemoryFiler::subjectOf($theme),
            array_map($this->fact(...), $theme->getFacts()->toArray()),
            $archived,
            $theme->synthesisFor(PrivacyLevel::PRIVATE),
            $theme->synthesisFor(PrivacyLevel::PUBLIC),
            !$theme->isCatchAll() && $theme->isSynthesisStale() && !$theme->getFacts()->isEmpty(),
            $theme->getSynthesisUpdatedAt()?->format(\DATE_ATOM),
            $theme->getPublicSummary(),
        );
    }

    public function fact(MemoryFact $fact): MemoryFactResource
    {
        return new MemoryFactResource(
            $fact->getId(),
            (string) $fact->getContent(),
            $fact->getPrivacy()->value,
            $fact->isDerived(),
            ($fact->getObservedAt() ?? $fact->getCreatedAt())?->format(\DATE_ATOM),
        );
    }

    public function archived(MemoryFactArchive $archived): MemoryArchiveResource
    {
        return new MemoryArchiveResource(
            (int) $archived->getId(),
            $archived->getContent(),
            $archived->getPrivacy()->value,
            $archived->getReason()->value,
            $archived->getReplacedBy(),
            $archived->getArchivedAt()->format(\DATE_ATOM),
        );
    }
}

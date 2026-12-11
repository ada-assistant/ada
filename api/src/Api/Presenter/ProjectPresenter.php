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

use App\Api\Resource\ProjectResource;
use App\Api\Resource\ProjectSummaryResource;
use App\Entity\Project;

final readonly class ProjectPresenter
{
    public function present(Project $project): ProjectResource
    {
        return new ProjectResource(
            $project->getId(),
            (string) $project->getName(),
            $project->getDescription(),
            $project->getContext(),
            $project->getInstructions(),
            $project->getCreatedAt()?->format(\DATE_ATOM),
        );
    }

    public function summary(Project $project, int $conversationCount, ?\DateTimeImmutable $lastActivityAt): ProjectSummaryResource
    {
        return new ProjectSummaryResource(
            $project->getId(),
            (string) $project->getName(),
            $project->getDescription(),
            $conversationCount,
            $lastActivityAt?->format(\DATE_ATOM),
        );
    }
}

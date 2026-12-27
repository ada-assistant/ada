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

use App\Api\Resource\ArtifactResource;
use App\Api\Resource\ArtifactVersionListResource;
use App\Api\Resource\ArtifactVersionResource;
use App\Entity\Artifact;
use App\Entity\ArtifactVersion;
use App\Repository\ArtifactVersionRepository;

final readonly class ArtifactPresenter
{
    public function __construct(private ArtifactVersionRepository $versions)
    {
    }

    public function present(Artifact $artifact, ArtifactVersion $version): ArtifactResource
    {
        return new ArtifactResource(
            $artifact->getUuid()->toRfc4122(),
            $artifact->getType()->value,
            $artifact->getTitle(),
            $artifact->getPrivacy()->value,
            $version->getNumber(),
            $artifact->getCurrentVersion(),
            $version->getAuthor()->value,
            $version->getContent(),
            $artifact->getByteSize(),
            $artifact->getConversation()?->getUuid()->toRfc4122(),
            $artifact->getCreatedAt()->format(\DATE_ATOM),
            $artifact->getUpdatedAt()->format(\DATE_ATOM),
            $artifact->isFileTruncated(),
        );
    }

    public function versions(Artifact $artifact): ArtifactVersionListResource
    {
        return new ArtifactVersionListResource(array_map(
            static fn (array $row): ArtifactVersionResource => new ArtifactVersionResource($row['number'], $row['author']->value, $row['byteSize'], $row['createdAt']->format(\DATE_ATOM)),
            $this->versions->summaries($artifact),
        ));
    }
}

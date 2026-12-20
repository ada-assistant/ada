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

namespace App\Dto\Web;

use App\Entity\Artifact;
use Symfony\Component\Serializer\Attribute\SerializedName;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * Payload of `PATCH /api/web/artifacts/{uuid}`: only what is sent changes. A `content` is a new version
 * written by the user, refused when `base_version` is given and is no longer the current one.
 */
final readonly class ArtifactRequest
{
    public function __construct(
        #[Assert\Length(min: 1, max: Artifact::MAX_TITLE_LENGTH, normalizer: 'trim')]
        public ?string $title = null,
        public ?string $content = null,
        #[Assert\Choice(choices: ['public', 'private'])]
        public ?string $privacy = null,
        // the version the content was edited from: a newer one is a 409 instead of being covered unseen
        #[SerializedName('base_version')]
        #[Assert\Positive]
        public ?int $baseVersion = null,
    ) {
    }
}

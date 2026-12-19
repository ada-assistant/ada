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

namespace App\Api\Resource;

use Symfony\Component\Serializer\Attribute\SerializedName;

final readonly class StepResource
{
    /**
     * @param list<MediaResource>        $media
     * @param list<StepResource>         $children  the calls a sub-task made inside this one
     * @param list<string>               $hosts     the sites whose links the call handed to the model
     * @param list<StepArgumentResource> $arguments what the model sent the tool, secrets masked
     */
    public function __construct(
        public string $tool,
        public string $label,
        public string $icon,
        public ?string $detail,
        #[SerializedName('started_at')]
        public string $startedAt,
        #[SerializedName('ended_at')]
        public ?string $endedAt,
        public ?bool $ok,
        public array $media = [],
        public array $children = [],
        public array $hosts = [],
        public array $arguments = [],
        public ?ArtifactRefResource $artifact = null,
    ) {
    }
}

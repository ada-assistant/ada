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

final readonly class ProjectResource
{
    public function __construct(
        public ?int $id,
        public string $name,
        public ?string $description,
        public ?string $context,
        public ?string $instructions,
        #[SerializedName('created_at')]
        public ?string $createdAt,
    ) {
    }
}

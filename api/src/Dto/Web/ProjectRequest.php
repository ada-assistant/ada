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

use Symfony\Component\Validator\Constraints as Assert;

/**
 * Payload of `POST /api/web/projects` and `PUT /api/web/projects/{id}` (a full replacement: a
 * field left out is cleared). Same rules as App\Form\ProjectType.
 */
final readonly class ProjectRequest
{
    public function __construct(
        #[Assert\NotBlank(normalizer: 'trim')]
        #[Assert\Length(max: 255)]
        public string $name,
        #[Assert\Length(max: 255)]
        public ?string $description = null,
        public ?string $context = null,
        public ?string $instructions = null,
    ) {
    }
}

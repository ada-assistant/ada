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
 * Payload of `PUT /api/web/conversations/{uuid}/messages/{id}`.
 */
final readonly class EditMessageRequest
{
    public function __construct(
        #[Assert\NotBlank(normalizer: 'trim')]
        #[Assert\Length(max: 100_000)]
        public string $content,
    ) {
    }
}

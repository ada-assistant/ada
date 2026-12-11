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
 * Payload of `POST /api/web/conversations/{uuid}/regenerate`: the error bubble's "retry with
 * another model" menu names a tier, a plain retry sends nothing.
 */
final readonly class RegenerateRequest
{
    public function __construct(
        #[Assert\Length(max: 255)]
        public ?string $tier = null,
    ) {
    }
}

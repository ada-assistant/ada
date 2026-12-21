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
 * Payload of `PUT /api/web/admin/config/{section}`: the whole section, as a JSON object. A secret
 * left out or empty keeps the stored one.
 */
final readonly class AdminConfigSectionRequest
{
    /**
     * @param array<string, mixed> $value
     */
    public function __construct(
        #[Assert\PositiveOrZero]
        public int $revision,
        public array $value = [],
    ) {
    }
}

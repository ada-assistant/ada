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

final readonly class StepArgumentResource
{
    /**
     * @param string|null $value null when the argument was sent but is never shown (a header, a token)
     */
    public function __construct(
        public string $name,
        public ?string $value,
    ) {
    }
}

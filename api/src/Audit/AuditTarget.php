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

namespace App\Audit;

/**
 * What was acted on: a kind, its id and a short name, never anything it holds.
 */
final readonly class AuditTarget
{
    public function __construct(
        public string $type,
        public int|string|null $id = null,
        public ?string $label = null,
    ) {
    }
}

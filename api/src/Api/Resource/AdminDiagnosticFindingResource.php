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

use OpenApi\Attributes as OA;

final readonly class AdminDiagnosticFindingResource
{
    public function __construct(
        public string $id,
        #[OA\Property(enum: ['ok', 'info', 'warning', 'error'])]
        public string $level,
        public string $label,
    ) {
    }
}

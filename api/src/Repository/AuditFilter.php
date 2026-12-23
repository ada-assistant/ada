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

namespace App\Repository;

use App\Enum\AuditAction;
use App\Enum\AuditOutcome;

final readonly class AuditFilter
{
    public function __construct(
        public ?AuditAction $action = null,
        public ?string $family = null,
        public ?AuditOutcome $outcome = null,
        public ?string $user = null,
        public ?\DateTimeImmutable $from = null,
        public ?\DateTimeImmutable $until = null,
    ) {
    }
}

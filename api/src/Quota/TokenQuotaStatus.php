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

namespace App\Quota;

final readonly class TokenQuotaStatus
{
    public function __construct(
        public int $inputUsed,
        public int $inputQuota,
        public int $outputUsed,
        public int $outputQuota,
        public bool $isExhausted,
        public \DateTimeImmutable $resetDate,
    ) {
    }
}

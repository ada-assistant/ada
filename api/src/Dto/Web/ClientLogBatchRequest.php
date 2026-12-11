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
 * Payload of `POST /api/web/client-logs`.
 */
final readonly class ClientLogBatchRequest
{
    /**
     * @param list<ClientLogEntry> $entries
     */
    public function __construct(
        #[Assert\Count(min: 1, max: 10)]
        #[Assert\Valid]
        public array $entries,
    ) {
    }
}

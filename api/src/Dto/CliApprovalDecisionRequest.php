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

namespace App\Dto;

use Symfony\Component\Validator\Constraints as Assert;

/**
 * Payload of `POST /api/cli/conversations/{uuid}/approvals/{id}`.
 */
final readonly class CliApprovalDecisionRequest
{
    public function __construct(
        #[Assert\Choice(choices: ['approve', 'deny'])]
        public string $decision,
        public bool $remember = false,
        // re-run the last user message after a `deny`, for a client that cannot ask again (`ada -p`)
        public bool $resubmit = false,
    ) {
    }
}

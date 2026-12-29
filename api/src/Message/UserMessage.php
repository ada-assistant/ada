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

namespace App\Message;

final readonly class UserMessage
{
    public function __construct(
        public string $content,
        public int $conversationId,
        public ?int $ownerId = null,
        // the user row, so the worker can read its attachments; absent on a message queued before they existed
        public ?int $chatMessageId = null,
        // the approval whose decision re-runs this turn: it goes on from the call that waited (ApprovalResumption)
        public ?int $resumedApprovalId = null,
    ) {
    }
}

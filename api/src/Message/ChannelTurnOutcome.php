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

// a turn of a messaging app conversation ended: what it left goes to its thread
final readonly class ChannelTurnOutcome
{
    public function __construct(
        public int $conversationId,
        public ?int $assistantMessageId = null,
    ) {
    }
}

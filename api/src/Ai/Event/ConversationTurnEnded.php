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

namespace App\Ai\Event;

/**
 * A turn is over, whatever its outcome: an answer, an error row, a spent quota, a call waiting for
 * an approval, or nothing visible at all. Everything is flushed; a listener reads the outcome back
 * from the database, the event only says where to look.
 */
final readonly class ConversationTurnEnded
{
    public function __construct(
        public int $conversationId,
        // null when the turn left no answer: its last row, a pending approval or nothing tell why
        public ?int $assistantMessageId = null,
    ) {
    }
}

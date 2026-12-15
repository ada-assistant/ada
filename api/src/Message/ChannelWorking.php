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

// keeps the "working" indicator of a platform alive while a turn runs: it re-queues itself until the turn ends
final readonly class ChannelWorking
{
    public function __construct(
        public int $conversationId,
        public int $beat = 0,
    ) {
    }
}

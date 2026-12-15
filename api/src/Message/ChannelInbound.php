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

use App\Channel\InboundEvent;

// something a messaging app told Ada, queued by its gateway or its webhook
final readonly class ChannelInbound
{
    public function __construct(
        public InboundEvent $event,
        // how many times it waited for the turn in progress in its thread
        public int $attempt = 0,
    ) {
    }
}

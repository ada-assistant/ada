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

namespace App\Channel;

// what a link token stands for: the external account that asked, and the message it wrote meanwhile
final readonly class PendingChannelLink
{
    public function __construct(
        public string $channel,
        public ExternalUser $user,
        public ?InboundEvent $parked = null,
    ) {
    }
}

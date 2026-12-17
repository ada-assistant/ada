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

// a line Ada says in private to an account of a messaging app, outside any conversation
final readonly class ChannelPrivateNotice
{
    public function __construct(
        public string $channel,
        public string $externalUserId,
        public string $text,
    ) {
    }
}

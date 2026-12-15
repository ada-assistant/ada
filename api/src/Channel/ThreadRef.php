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

/**
 * Where to answer. The key is written by the platform's gateway and only its adapter reads it
 * back (a channel and a root post, a chat id): the framework compares it and stores it, nothing else.
 */
final readonly class ThreadRef
{
    public function __construct(
        public string $channel,
        public string $key,
        public bool $direct = true,
    ) {
    }
}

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

namespace App\Channel\Mattermost;

use App\Channel\ThreadRef;

/**
 * What a thread key means on Mattermost: `channelId:rootId`. A post that answers nothing is the
 * root of its own thread, so the first message of a conversation and its replies share one key.
 */
final readonly class MattermostThread
{
    private function __construct(
        public string $channelId,
        public string $rootId,
    ) {
    }

    public static function key(string $channelId, string $rootId): string
    {
        return $channelId.':'.$rootId;
    }

    public static function of(ThreadRef $thread): self
    {
        [$channelId, $rootId] = explode(':', $thread->key, 2) + [1 => ''];

        return new self($channelId, $rootId);
    }
}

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
 * What a platform can do, so the framework never branches on its name.
 */
final readonly class ChannelCapabilities
{
    /**
     * @param int      $maxLength           characters one message holds
     * @param bool     $nativeThreads       false when a private chat is one endless thread: "new" starts a conversation
     * @param int      $maxButtonData       bytes a button may carry back
     * @param int|null $workingIndicatorTtl seconds a "working" indicator lasts before it must be sent again; null when there is none
     */
    public function __construct(
        public int $maxLength,
        public ChannelDialect $dialect = ChannelDialect::MARKDOWN,
        public bool $nativeThreads = true,
        public bool $buttons = true,
        public int $maxButtonData = 64,
        public ?int $workingIndicatorTtl = null,
        public bool $canFetchHistory = false,
    ) {
    }
}

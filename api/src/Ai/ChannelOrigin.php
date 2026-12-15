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

namespace App\Ai;

use App\Enum\ConversationSurface;

/**
 * What a conversation started from a messaging app brings along: the thread it lives in, written
 * with the conversation so the worker never ends a turn it could not answer anywhere.
 */
final readonly class ChannelOrigin
{
    /**
     * @param string|null $placeholderRef the "answer coming" message already shown in the thread
     * @param string|null $authorName     who wrote the first message, in a thread several people write in
     * @param string|null $contextRef     the newest message of the thread already given to the model
     */
    public function __construct(
        public ConversationSurface $surface,
        public string $channel,
        public string $threadKey,
        public int $generation = 0,
        public ?string $placeholderRef = null,
        public ?string $authorName = null,
        public ?string $contextRef = null,
    ) {
        if (!\in_array($surface, [ConversationSurface::DIRECT, ConversationSurface::SHARED], true)) {
            throw new \LogicException('A messaging app conversation is direct or shared.');
        }
    }
}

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

// the answer of a messaging app conversation as far as it is written: shown in place of the "answer coming" message
final readonly class ChannelReplyProgress
{
    /**
     * @param string      $text      everything written so far, never a delta: a replay shows the same thing
     * @param string|null $toolLabel what Ada is doing while nothing is written yet
     */
    public function __construct(
        public int $conversationId,
        public string $text,
        public ?string $toolLabel,
        public int $sentAt,
    ) {
    }
}

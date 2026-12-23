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

namespace App\Messenger;

/**
 * What may be shown of a failed message: a message holds a user's words, an e-mail with a reset link or a
 * webhook payload, and an exception's text may quote any of them.
 */
final readonly class FailedMessage
{
    public function __construct(
        public string $id,
        public string $class,
        public ?string $transport,
        public ?\DateTimeImmutable $failedAt,
        public int $attempts,
        public ?string $errorClass,
        public bool $replayable,
        public ?int $conversationId = null,
        public ?int $taskId = null,
        public ?int $ownerId = null,
    ) {
    }
}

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

use App\Enum\TaskTrigger;

final readonly class RunScheduledTask
{
    public function __construct(
        public int $taskId,
        // due time of this occurrence, set only by the scheduler dispatcher — lets the handler
        // deduplicate a re-delivery; null for a manual "run now" (never deduplicated)
        public ?\DateTimeImmutable $scheduledFor = null,
        // what started the run; null for a manual "run now"
        public ?TaskTrigger $trigger = null,
        // what the trigger saw, as a SecretCipher ciphertext: it is third-party content crossing the queue
        public ?string $payload = null,
    ) {
    }
}

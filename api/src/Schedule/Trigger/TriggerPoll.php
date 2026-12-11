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

namespace App\Schedule\Trigger;

/**
 * What one pass saw: the cursor to store, and the content that starts a run (null when nothing is new).
 */
final readonly class TriggerPoll
{
    /**
     * @param array<string, mixed>|null $cursor
     */
    public function __construct(
        public ?array $cursor,
        public ?string $payload = null,
    ) {
    }
}

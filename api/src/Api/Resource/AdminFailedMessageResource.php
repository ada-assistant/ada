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

namespace App\Api\Resource;

final readonly class AdminFailedMessageResource
{
    public function __construct(
        public string $id,
        public string $message,
        public ?string $transport,
        public ?string $failed_at,
        public int $attempts,
        public ?string $error_class,
        public bool $replayable,
        public ?int $conversation_id,
        public ?int $task_id,
        public ?int $owner_id,
    ) {
    }
}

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

namespace App\Dto\Web;

use Symfony\Component\Serializer\Attribute\SerializedName;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * Payload of `POST /api/web/conversations` and `POST /api/web/conversations/{uuid}/messages`.
 * The "not blank" rule lives in the controller, which trims the message first.
 */
final readonly class WebMessageRequest
{
    // same bound as the CLI's, for the same reason: it caps a scripted session's worst case without
    // constraining an ordinary message
    private const int MAX_MESSAGE_LENGTH = 100_000;

    public function __construct(
        #[Assert\Length(max: self::MAX_MESSAGE_LENGTH)]
        public string $message = '',
        public ?string $tier = null,
        // Conversation::$reasoning is a 255-wide column; an unknown mode within that is clamped at read time
        #[Assert\Length(max: 255)]
        public ?string $reasoning = null,
        #[SerializedName('project_id')]
        public ?int $projectId = null,
        // read when a conversation starts; a message added to an existing one cannot change it
        public bool $temporary = false,
        // read when a conversation starts: the run of a scheduled task whose result the message asks about
        #[Assert\Positive]
        #[SerializedName('task_run_id')]
        public ?int $taskRunId = null,
    ) {
    }
}

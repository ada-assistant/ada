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

use App\Schedule\Draft\TaskDraftGenerator;
use Symfony\Component\Serializer\Attribute\SerializedName;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * Payload of `POST /api/web/scheduled-tasks/draft`: a sentence, or a message of a conversation. One of the two.
 */
final readonly class TaskDraftRequest
{
    public function __construct(
        #[Assert\Length(max: TaskDraftGenerator::MAX_TEXT)]
        public ?string $text = null,
        #[Assert\Positive]
        #[SerializedName('message_id')]
        public ?int $messageId = null,
    ) {
    }

    #[Assert\IsTrue(message: 'form.scheduled_task.draft.one_of')]
    public function isExactlyOneSource(): bool
    {
        return (null !== $this->text && '' !== trim($this->text)) xor null !== $this->messageId;
    }
}

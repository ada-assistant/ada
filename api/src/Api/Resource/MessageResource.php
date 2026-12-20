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

use Symfony\Component\Serializer\Attribute\SerializedName;

final readonly class MessageResource
{
    /**
     * @param list<SourceResource> $sources
     * @param list<StepResource>   $steps
     * @param list<MediaResource>  $attachments what the user attached to this message
     */
    public function __construct(
        public ?int $id,
        public ?string $role,
        public ?string $content,
        public bool $error,
        // the trace itself is never exposed, only the fact there is one
        #[SerializedName('has_reasoning')]
        public bool $hasReasoning,
        #[SerializedName('created_at')]
        public ?string $createdAt,
        public array $sources,
        public ?string $model = null,
        #[SerializedName('reasoning_mode')]
        public ?string $reasoningMode = null,
        public array $steps = [],
        #[SerializedName('duration_ms')]
        public ?int $durationMs = null,
        public array $attachments = [],
        // who wrote a user message, in a conversation several people write in
        #[SerializedName('author_name')]
        public ?string $authorName = null,
        // the scheduled task's result this message asks about: `content` is then the question alone
        public ?MessageQuoteResource $quote = null,
    ) {
    }
}

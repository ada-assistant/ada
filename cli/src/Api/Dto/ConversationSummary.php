<?php

declare(strict_types=1);

namespace Ada\Cli\Api\Dto;

final readonly class ConversationSummary
{
    public function __construct(
        public string $uuid,
        public int $id,
        public ?string $title,
        public bool $titlePending,
        public ?string $model,
        public ?string $lastActivityAt,
        public ?string $createdAt,
        // the hash of the folder it was started in, null when the server does not say
        public ?string $workspace = null,
        public bool $webVisible = false,
    ) {
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function fromArray(array $data): self
    {
        return new self(
            (string) $data['uuid'],
            (int) $data['id'],
            isset($data['title']) ? (string) $data['title'] : null,
            (bool) ($data['title_pending'] ?? false),
            isset($data['model']) ? (string) $data['model'] : null,
            isset($data['last_activity_at']) ? (string) $data['last_activity_at'] : null,
            isset($data['created_at']) ? (string) $data['created_at'] : null,
            isset($data['workspace']) ? (string) $data['workspace'] : null,
            (bool) ($data['web_visible'] ?? false),
        );
    }
}

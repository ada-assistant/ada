<?php

declare(strict_types=1);

namespace Ada\Cli\Api\Dto;

final readonly class ConversationMessage
{
    public function __construct(
        public int $id,
        public string $role,
        public string $content,
        public ?string $createdAt,
        public bool $isError = false,
    ) {
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function fromArray(array $data): self
    {
        return new self(
            (int) $data['id'],
            (string) $data['role'],
            (string) $data['content'],
            isset($data['created_at']) ? (string) $data['created_at'] : null,
            (bool) ($data['error'] ?? false),
        );
    }
}

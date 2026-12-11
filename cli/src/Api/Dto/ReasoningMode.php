<?php

declare(strict_types=1);

namespace Ada\Cli\Api\Dto;

final readonly class ReasoningMode
{
    public function __construct(
        public string $name,
        public string $label,
        public string $description,
        public bool $isDefault = false,
    ) {
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function fromArray(array $data): self
    {
        return new self((string) $data['name'], (string) $data['label'], (string) $data['description'], (bool) ($data['is_default'] ?? false));
    }
}

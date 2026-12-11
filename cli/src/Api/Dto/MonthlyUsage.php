<?php

declare(strict_types=1);

namespace Ada\Cli\Api\Dto;

final readonly class MonthlyUsage
{
    public function __construct(
        public int $inputUsed,
        public int $inputQuota,
        public int $outputUsed,
        public int $outputQuota,
        public ?string $resetDate,
    ) {
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function fromArray(array $data): self
    {
        return new self(
            (int) ($data['input_used'] ?? 0),
            (int) ($data['input_quota'] ?? 0),
            (int) ($data['output_used'] ?? 0),
            (int) ($data['output_quota'] ?? 0),
            isset($data['reset_date']) ? (string) $data['reset_date'] : null,
        );
    }
}

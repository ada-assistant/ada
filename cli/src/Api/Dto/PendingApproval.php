<?php

declare(strict_types=1);

namespace Ada\Cli\Api\Dto;

final readonly class PendingApproval
{
    /**
     * @param array<string, mixed> $arguments
     */
    public function __construct(
        public int $id,
        public string $toolName,
        public string $toolLabel,
        public string $argumentsSummary,
        public array $arguments,
    ) {
    }

    public function withToolName(string $toolName): self
    {
        return new self($this->id, $toolName, $this->toolLabel, $this->argumentsSummary, $this->arguments);
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function fromArray(array $data): self
    {
        return new self(
            (int) $data['id'],
            (string) $data['tool_name'],
            (string) $data['tool_label'],
            (string) $data['arguments_summary'],
            \is_array($data['arguments'] ?? null) ? $data['arguments'] : [],
        );
    }
}

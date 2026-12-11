<?php

declare(strict_types=1);

namespace Ada\Cli\Api\Dto;

/**
 * What one message may carry, as `/api/cli/me` announces it. The server checks again: these limits only let
 * the CLI refuse a file before it leaves the machine.
 */
final readonly class UploadLimits
{
    public function __construct(
        public int $maxFileBytes,
        public int $maxFiles,
        public int $maxTotalBytes,
    ) {
    }

    /** the server's own defaults, for one that does not announce its limits yet */
    public static function defaults(): self
    {
        return new self(10 * 1024 * 1024, 5, 30 * 1024 * 1024);
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function fromArray(array $data): self
    {
        $defaults = self::defaults();

        return new self(
            max(1, (int) ($data['max_file_bytes'] ?? $defaults->maxFileBytes)),
            max(1, (int) ($data['max_files'] ?? $defaults->maxFiles)),
            max(1, (int) ($data['max_total_bytes'] ?? $defaults->maxTotalBytes)),
        );
    }
}

<?php

declare(strict_types=1);

namespace Ada\Cli\Agent;

/**
 * A file the user chose to send with a message: already resolved through the policy, read-checked and typed.
 */
final readonly class Attachment
{
    public function __construct(
        public string $path,
        public string $name,
        public string $mime,
        public int $size,
        public bool $isImage,
    ) {
    }
}

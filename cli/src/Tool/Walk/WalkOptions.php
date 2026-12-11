<?php

declare(strict_types=1);

namespace Ada\Cli\Tool\Walk;

final readonly class WalkOptions
{
    public function __construct(
        public bool $includeHidden = false,
        public bool $includeIgnored = false,
        public ?int $maxDepth = null,
    ) {
    }
}

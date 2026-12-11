<?php

declare(strict_types=1);

namespace Ada\Cli\Tui\Transcript;

use Symfony\Component\Tui\Widget\ContainerWidget;

final readonly class TranscriptBlock
{
    public function __construct(
        public BlockRole $role,
        public string $text,
        public ContainerWidget $widget,
    ) {
    }
}

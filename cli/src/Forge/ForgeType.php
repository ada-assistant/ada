<?php

declare(strict_types=1);

namespace Ada\Cli\Forge;

enum ForgeType: string
{
    case GitHub = 'github';
    case GitLab = 'gitlab';

    public function label(): string
    {
        return match ($this) {
            self::GitHub => 'GitHub',
            self::GitLab => 'GitLab',
        };
    }

    public function binary(): string
    {
        return match ($this) {
            self::GitHub => 'gh',
            self::GitLab => 'glab',
        };
    }

    public function loginCommand(string $host): string
    {
        return \sprintf('%s auth login --hostname %s', $this->binary(), $host);
    }
}

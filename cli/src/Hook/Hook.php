<?php

declare(strict_types=1);

namespace Ada\Cli\Hook;

final readonly class Hook
{
    public const string PERSONAL = 'personal';
    public const string PROJECT = 'project';

    /**
     * @param list<string>                 $tools  the tools it applies to, none for all of them
     * @param self::PERSONAL|self::PROJECT $source
     */
    public function __construct(
        public HookEvent $event,
        public string $run,
        public array $tools,
        public string $source,
    ) {
    }

    public function appliesTo(string $tool): bool
    {
        return [] === $this->tools || \in_array($tool, $this->tools, true);
    }
}

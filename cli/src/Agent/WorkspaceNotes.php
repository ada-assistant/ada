<?php

declare(strict_types=1);

namespace Ada\Cli\Agent;

/**
 * The instructions found for a workspace, by source.
 */
final readonly class WorkspaceNotes
{
    public function __construct(
        public ?string $personal = null,
        public ?string $project = null,
        public ?string $nested = null,
        public ?string $skills = null,
    ) {
    }

    public function full(): ?string
    {
        return self::join([$this->personal, $this->project, $this->nested, $this->skills]);
    }

    /**
     * @param list<?string> $sections
     */
    private static function join(array $sections): ?string
    {
        $sections = array_filter($sections, static fn (?string $section): bool => null !== $section);

        return [] === $sections ? null : implode("\n\n", $sections);
    }
}

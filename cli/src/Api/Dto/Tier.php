<?php

declare(strict_types=1);

namespace Ada\Cli\Api\Dto;

/**
 * One entry of `GET /api/cli/tiers` (App\Controller\Api\CliTierController). `privacy` is what
 * feeds the TUI's banner — "public" means local tools never reach this tier server-side
 * (App\Mcp\McpCatalog::deviceSource()), so the banner is informational, not the actual control.
 */
final readonly class Tier
{
    /**
     * @param list<ReasoningMode> $reasoningModes
     */
    public function __construct(
        public string $name,
        public string $label,
        public string $description,
        public bool $isDefault,
        public string $privacy,
        public array $reasoningModes,
        public bool $vision = false,
        public ?int $contextBudget = null,
    ) {
    }

    public function isPublic(): bool
    {
        return 'public' === $this->privacy;
    }

    /** the mode the server flags as default, else the first one (an older server sends no flag) */
    public function defaultReasoningMode(): ?ReasoningMode
    {
        foreach ($this->reasoningModes as $mode) {
            if ($mode->isDefault) {
                return $mode;
            }
        }

        return $this->reasoningModes[0] ?? null;
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function fromArray(array $data): self
    {
        $reasoning = \is_array($data['reasoning'] ?? null) ? $data['reasoning'] : [];

        return new self(
            (string) $data['name'],
            (string) $data['label'],
            (string) $data['description'],
            (bool) $data['is_default'],
            (string) ($data['privacy'] ?? 'public'),
            array_map(ReasoningMode::fromArray(...), $reasoning),
            (bool) ($data['vision'] ?? false),
            isset($data['context_budget']) ? (int) $data['context_budget'] : null,
        );
    }
}

<?php

declare(strict_types=1);

namespace Ada\Cli\Tui\Prompt;

use Ada\Cli\Api\Dto\ReasoningMode;
use Ada\Cli\Api\Dto\Tier;
use Ada\Cli\Tui\TerminalText;
use Symfony\Component\Tui\Input\KeyParser;
use Symfony\Component\Tui\Style\Style;

/**
 * `/model`: the tier list, then — for a tier that offers several — its reasoning modes. Escape
 * dismisses it at either step, and nothing is applied until the last one is answered.
 */
final class TierPrompt implements PromptInterface
{
    private ?Tier $chosen = null;

    /**
     * @param list<Tier>                               $tiers
     * @param \Closure(Tier, ReasoningMode|null): void $onPick
     */
    public function __construct(
        private readonly array $tiers,
        private readonly \Closure $onPick,
    ) {
    }

    public function header(): string
    {
        return null === $this->chosen
            ? 'Select the tier for your next message:'
            : \sprintf('Select the reasoning mode for %s:', TerminalText::sanitize($this->chosen->label));
    }

    public function headerStyle(): ?Style
    {
        return null;
    }

    public function tabBar(): ?string
    {
        return null;
    }

    public function items(): array
    {
        if (null !== $this->chosen) {
            return array_map(
                fn (ReasoningMode $mode): array => [
                    'value' => $mode->name,
                    'label' => $mode->label.($mode === $this->chosen->defaultReasoningMode() ? ' (default)' : ''),
                    'description' => $mode->description,
                ],
                $this->chosen->reasoningModes,
            );
        }

        return array_map(
            static fn (Tier $tier): array => [
                'value' => $tier->name,
                'label' => $tier->label.($tier->isPublic() ? ' (public)' : ' (private)'),
                'description' => $tier->description,
            ],
            $this->tiers,
        );
    }

    public function selectedIndex(): ?int
    {
        return null === $this->chosen ? null : 0;
    }

    public function status(): ?string
    {
        return null;
    }

    public function notification(): ?array
    {
        return null;
    }

    public function isCancellable(): bool
    {
        return true;
    }

    public function onSelect(string $value, string $label): PromptStep
    {
        if (null === $this->chosen) {
            $tier = $this->find($this->tiers, $value);
            if (null === $tier) {
                return PromptStep::finished();
            }

            if ([] === $tier->reasoningModes) {
                ($this->onPick)($tier, null);

                return PromptStep::finished();
            }

            $this->chosen = $tier;

            return PromptStep::continue();
        }

        ($this->onPick)($this->chosen, $this->find($this->chosen->reasoningModes, $value));

        return PromptStep::finished();
    }

    public function onFreeText(string $text): PromptStep
    {
        return PromptStep::finished();
    }

    public function onKey(string $data, KeyParser $parser): bool
    {
        return false;
    }

    /**
     * @template T of Tier|ReasoningMode
     *
     * @param list<T> $candidates
     *
     * @return T|null
     */
    private function find(array $candidates, string $name): Tier|ReasoningMode|null
    {
        foreach ($candidates as $candidate) {
            if ($candidate->name === $name) {
                return $candidate;
            }
        }

        return null;
    }
}

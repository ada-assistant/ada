<?php

declare(strict_types=1);

namespace Ada\Cli\Tui\Prompt;

use Symfony\Component\Tui\Input\KeyParser;
use Symfony\Component\Tui\Style\Style;
use Symfony\Component\Tui\Terminal\ProgramStatus\ProgramBlockKind;

/**
 * The decision on a proposed plan. Escape means "keep planning": it never approves and never drops
 * anything.
 */
final class PlanPrompt implements PromptInterface, ReactsToCancel
{
    public const string APPROVE = 'approve';
    public const string KEEP = 'keep';
    public const string CANCEL = 'cancel';

    /**
     * @param \Closure(string): void $onDecision receives APPROVE, KEEP or CANCEL
     */
    public function __construct(private readonly \Closure $onDecision)
    {
    }

    public function header(): string
    {
        return '📋 Proposed plan — what now?';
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
        return [
            ['value' => self::APPROVE, 'label' => 'Approve', 'description' => 'leave plan mode and carry the plan out'],
            ['value' => self::KEEP, 'label' => 'Keep planning', 'description' => 'stay in plan mode and tell ada what to change'],
            ['value' => self::CANCEL, 'label' => 'Cancel', 'description' => 'drop the plan and leave plan mode'],
        ];
    }

    public function selectedIndex(): ?int
    {
        return null;
    }

    public function status(): ?string
    {
        return null;
    }

    public function notification(): array
    {
        return ['kind' => ProgramBlockKind::Permission, 'title' => 'Ada — plan', 'body' => 'A plan is waiting for your decision'];
    }

    public function isCancellable(): bool
    {
        return true;
    }

    public function onSelect(string $value, string $label): PromptStep
    {
        ($this->onDecision)($value);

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

    public function onCancel(): void
    {
        ($this->onDecision)(self::KEEP);
    }
}

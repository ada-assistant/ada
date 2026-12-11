<?php

declare(strict_types=1);

namespace Ada\Cli\Tui\Plan;

use Ada\Cli\Policy\PlanMode;
use Ada\Cli\Session\ChatSessionInterface;
use Ada\Cli\Tui\Prompt\PlanPrompt;
use Ada\Cli\Tui\Prompt\PromptController;
use Ada\Cli\Tui\TerminalText;
use Ada\Cli\Tui\Transcript\Transcript;

/**
 * The `plan_propose` plans: the decision would start a new turn, so the prompt waits for the turn
 * that proposed to be over. Approving leaves plan mode and says so to the model as an ordinary
 * message; the prompt is queued behind any approval or question already on screen.
 */
final class PlanController
{
    public const string APPROVED_MESSAGE = 'Plan approved: plan mode is off, carry the plan out.';

    private ?string $held = null;

    /**
     * @param \Closure(): ?ChatSessionInterface $session
     * @param \Closure(): bool                  $turnInFlight
     * @param \Closure(string): void            $submit        sends the decision as the next message
     * @param \Closure(): void                  $onModeChanged
     */
    public function __construct(
        private readonly PromptController $prompts,
        private readonly Transcript $transcript,
        private readonly PlanMode $mode,
        private readonly \Closure $session,
        private readonly \Closure $turnInFlight,
        private readonly \Closure $submit,
        private readonly \Closure $onModeChanged,
    ) {
    }

    /**
     * @param array<string, mixed> $event a `cli.plan`
     */
    public function onPlan(array $event): void
    {
        $plan = \is_string($event['plan'] ?? null) ? $event['plan'] : '';
        if ('' === $plan) {
            return;
        }

        $this->show($plan);
    }

    public function show(string $plan): void
    {
        if (($this->turnInFlight)()) {
            $this->held = $plan;

            return;
        }

        $this->transcript->addSystem("**Proposed plan**\n\n".TerminalText::sanitize($plan));
        $this->prompts->enqueue(new PlanPrompt(function (string $decision): void {
            ($this->session)()?->dismissPlan();
            match ($decision) {
                PlanPrompt::APPROVE => $this->approve(),
                PlanPrompt::CANCEL => $this->drop(),
                default => $this->transcript->addSystem('_Still in plan mode — tell ada what to change._'),
            };
        }));
    }

    public function showHeld(): void
    {
        if (null === $this->held) {
            return;
        }

        $plan = $this->held;
        $this->held = null;
        $this->show($plan);
    }

    public function forget(): void
    {
        $this->held = null;
        ($this->session)()?->dismissPlan();
    }

    private function approve(): void
    {
        $this->mode->leave();
        ($this->onModeChanged)();
        ($this->submit)(self::APPROVED_MESSAGE);
    }

    private function drop(): void
    {
        $this->mode->leave();
        ($this->onModeChanged)();
        $this->transcript->addSystem('_Plan dropped; plan mode is off._');
    }
}

<?php

declare(strict_types=1);

/*
 * This file is part of the Ada application.
 *
 * (c) Loïc Sapone <loic@sapone.fr>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace App\Ai\Subagent;

use App\Ai\Tier\Tier;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Clock\NativeClock;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Contracts\Service\ResetInterface;

/**
 * Request-scoped "a delegated sub-task is running right now" flag (same pattern as
 * ConversationContext). SubagentRunner opens it around the blocking Agent::call(), and the two
 * subagent input processors key off it — that is what makes the read-only tool filter, the
 * iteration budget and the cancellation checkpoint re-apply on every one of the sub-agent's tool
 * round-trips instead of only on its first completion.
 *
 * It also carries the parent turn's two cross-delegation budgets: the delegation count and the
 * wall-clock deadline. The clock one is what keeps a turn inside the messenger transport's redelivery timeout
 * (1200s): the per-delegation iteration budget bounds *rounds*, not *time*, and a round is a
 * completion (idle timeout ADA_HTTP_TIMEOUT, no max_duration) plus its tool calls — three
 * delegations of five rounds can outlast the redelivery timeout, at which point the transport re-delivers the
 * parent UserMessage and the whole turn runs twice.
 *
 * The state deliberately does not travel through $options: the generic ModelClient merges call
 * options straight into the HTTP body, so a marker option would leak to the provider.
 */
class SubagentScope implements ResetInterface
{
    // what belongs to one running sub-task, by its slot ('' when delegations do not overlap): several
    // of one round run side by side (App\Ai\Toolbox\DelegationInterleavingExecutor)
    /** @var array<int|string, array{iteration: int, tier: ?Tier, sliceEndsAt: ?float}> */
    private array $running = [];
    private int $delegations = 0;
    private ?\DateTimeImmutable $turnStartedAt = null;
    /** @var list<string> */
    private array $reports = [];

    public function __construct(
        private readonly ClockInterface $clock = new NativeClock(),
        // 0 or less disables the deadline — same escape hatch as advanced.context_budget_tokens
        #[Autowire('%env(float:ada:ADA_SUBAGENT_MAX_DURATION)%')]
        private readonly float $maxDuration = 600.0,
        #[Autowire('%env(int:ada:ADA_SUBAGENT_MAX_DELEGATIONS)%')]
        private readonly int $maxDelegations = 3,
        private readonly ?DelegationSlot $slot = null,
    ) {
    }

    // the sub-task's own tier, which App\Privacy\PrivacyPolicy reads instead of the parent
    // conversation's — a delegation may target a different, more permissive tier, and memory
    // rendered for it must be filtered against *that* tier, not the one that opened it.
    // Nullable so the many pre-existing "is a sub-task running at all" tests need not supply one
    // (PrivacyPolicy falls back to the parent conversation's tier when it is absent); the real
    // caller, SubagentRunner, always passes one.
    public function enter(?Tier $tier = null): void
    {
        $this->running[$this->key()] = ['iteration' => 0, 'tier' => $tier, 'sliceEndsAt' => $this->sliceEnd()];
    }

    public function leave(): void
    {
        unset($this->running[$this->key()]);
    }

    public function isActive(): bool
    {
        return isset($this->running[$this->key()]);
    }

    public function activeTier(): ?Tier
    {
        return $this->running[$this->key()]['tier'] ?? null;
    }

    /**
     * @return int the 1-based index of the sub-agent completion about to be requested
     */
    public function nextIteration(): int
    {
        $key = $this->key();
        if (!isset($this->running[$key])) {
            return 1;
        }

        return ++$this->running[$key]['iteration'];
    }

    /**
     * Counts delegations for the whole parent turn and starts its wall-clock budget on the first
     * one, so both survive enter()/leave() and are only cleared by reset() (the services_resetter
     * runs between Messenger messages).
     */
    public function registerDelegation(): int
    {
        $this->turnStartedAt ??= $this->clock->now();

        return ++$this->delegations;
    }

    public function delegationsThisTurn(): int
    {
        return $this->delegations;
    }

    // kept here, not read back from the transcript: the context budget may have shrunk them there
    public function recordReport(string $report): void
    {
        $this->reports[] = $report;
    }

    /**
     * @return list<string> what this turn's delegations reported, oldest first
     */
    public function reports(): array
    {
        return $this->reports;
    }

    // what DelegateTaskTool would refuse: the model is better off not being offered the tool
    public function isDelegationExhausted(): bool
    {
        return $this->delegations >= $this->maxDelegations || $this->isTimeExhausted();
    }

    /**
     * Time spent in delegation since the first one of this turn — including the parent's own
     * completions in between, which is the point: what has to stay under the redelivery timeout is the turn.
     */
    public function elapsedSeconds(): float
    {
        if (null === $this->turnStartedAt) {
            return 0.0;
        }

        return (float) $this->clock->now()->format('U.u') - (float) $this->turnStartedAt->format('U.u');
    }

    /**
     * Inside a sub-task the deadline is its own slice, so the first delegation cannot spend the turn's
     * whole budget and leave the next ones refused; outside, it is the turn's.
     */
    public function isTimeExhausted(): bool
    {
        $sliceEndsAt = $this->running[$this->key()]['sliceEndsAt'] ?? null;
        if (null !== $sliceEndsAt) {
            return $this->now() >= $sliceEndsAt;
        }

        return $this->maxDuration > 0 && null !== $this->turnStartedAt && $this->elapsedSeconds() >= $this->maxDuration;
    }

    private function now(): float
    {
        return (float) $this->clock->now()->format('U.u');
    }

    /**
     * An equal share of the turn's budget, never past its end. enter() runs after
     * registerDelegation(), so the turn has started by then.
     */
    private function sliceEnd(): ?float
    {
        if ($this->maxDuration <= 0 || null === $this->turnStartedAt) {
            return null;
        }

        $turnEnd = (float) $this->turnStartedAt->format('U.u') + $this->maxDuration;

        return min($turnEnd, $this->now() + $this->maxDuration / max(1, $this->maxDelegations));
    }

    public function reset(): void
    {
        $this->running = [];
        $this->delegations = 0;
        $this->turnStartedAt = null;
        $this->reports = [];
    }

    /**
     * The delegation that has the hand while several run side by side, null otherwise: code that waits
     * (the device transport) gives the hand back instead of sleeping, and what is kept per sub-task
     * (its connection to the device) is filed under it.
     */
    public function slot(): ?int
    {
        return $this->slot?->current();
    }

    private function key(): int|string
    {
        return $this->slot?->current() ?? '';
    }
}

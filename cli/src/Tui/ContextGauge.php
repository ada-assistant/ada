<?php

declare(strict_types=1);

namespace Ada\Cli\Tui;

use Ada\Cli\Session\ChatSessionInterface;

/**
 * What the last request weighed (the tokens the model read: prompt, tools, history, tool results) and
 * the ceiling the server puts on it: the one of the conversation's tier, else the instance's. Both are
 * asked once per login, on first use: a server that cannot say leaves the gauge with the size alone.
 */
final class ContextGauge
{
    private ?int $used = null;
    private bool $ceilingLoaded = false;
    private ?int $ceiling = null;

    /** @var array<string, int> */
    private array $byTier = [];
    private ?string $defaultTier = null;

    /**
     * @param \Closure(): ?ChatSessionInterface $session
     * @param (\Closure(): ?string)|null        $tier    the name of the conversation's tier, null for the server's default
     */
    public function __construct(private readonly \Closure $session, private readonly ?\Closure $tier = null)
    {
    }

    public function used(): ?int
    {
        return $this->used;
    }

    public function set(?int $used): void
    {
        $this->used = $used;
    }

    public function clear(): void
    {
        $this->used = null;
    }

    /**
     * @param array<string, mixed> $event an `assistant_final`
     *
     * @return bool whether the event carried a size
     */
    public function readFinalUsage(array $event): bool
    {
        $usage = $event['usage'] ?? null;
        if (!\is_array($usage) || !\is_int($usage['context_tokens'] ?? null)) {
            return false;
        }

        $this->used = $usage['context_tokens'];

        return true;
    }

    public function ceiling(): ?int
    {
        if (null === $this->used) {
            return null;
        }

        $session = ($this->session)();
        if (!$this->ceilingLoaded && null !== $session) {
            $this->ceilingLoaded = true;
            try {
                $this->ceiling = $session->me()->contextBudget;
            } catch (\Throwable) {
                $this->ceiling = null;
            }

            $this->byTier = [];
            $this->defaultTier = null;
            try {
                foreach ($session->tiers() as $tier) {
                    if (null !== $tier->contextBudget && $tier->contextBudget > 0) {
                        $this->byTier[$tier->name] = $tier->contextBudget;
                    }

                    if ($tier->isDefault) {
                        $this->defaultTier = $tier->name;
                    }
                }
            } catch (\Throwable) {
            }
        }

        $name = (null === $this->tier ? null : ($this->tier)()) ?? $this->defaultTier;

        return $this->byTier[$name ?? ''] ?? $this->ceiling;
    }

    public function forgetCeiling(): void
    {
        $this->ceilingLoaded = false;
    }
}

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

namespace App\Ai\Debug;

use Symfony\Contracts\Service\ResetInterface;

/**
 * Hands the first round's fingerprint from App\Ai\Round\PromptFingerprintRoundProcessor — the
 * only place the resolved tools[] are visible — to AssistantStreamer, which logs it once the
 * turn is over, along with what a later round of the same turn rewrote: between two rounds nothing
 * ahead of the new tool results has a reason to move, and whatever does costs the provider's cache of
 * everything the turn has read. Request-scoped like App\Ai\Subagent\SubagentUsageCollector: reset
 * between two Messenger messages, and drained by the streamer itself.
 */
class PromptFingerprintCollector implements ResetInterface
{
    private ?PromptFingerprint $first = null;
    private ?PromptFingerprint $last = null;
    /** @var array<string, true> */
    private array $rewritten = [];

    public function record(PromptFingerprint $fingerprint): void
    {
        foreach (null !== $this->last ? $fingerprint->rewrites($this->last) : [] as $part) {
            $this->rewritten[$part] = true;
        }

        // the first round is the turn's: later ones carry the same prefix plus this turn's own tool results
        $this->first ??= $fingerprint;
        $this->last = $fingerprint;
    }

    public function has(): bool
    {
        return null !== $this->first;
    }

    public function take(): ?PromptFingerprint
    {
        $taken = $this->first;
        $this->first = null;
        $this->last = null;

        return $taken;
    }

    /**
     * @return list<string> the parts a round of this turn sent differently from the round before, in the order they moved
     */
    public function takeRewritten(): array
    {
        $rewritten = array_keys($this->rewritten);
        $this->rewritten = [];

        return $rewritten;
    }

    public function reset(): void
    {
        $this->first = null;
        $this->last = null;
        $this->rewritten = [];
    }
}

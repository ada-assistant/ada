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
 * turn is over. Request-scoped like App\Ai\Subagent\SubagentUsageCollector: reset between two
 * Messenger messages, and drained by the streamer itself.
 */
class PromptFingerprintCollector implements ResetInterface
{
    private ?PromptFingerprint $fingerprint = null;

    public function record(PromptFingerprint $fingerprint): void
    {
        // first round only: later rounds carry the same prefix plus this turn's own tool results
        $this->fingerprint ??= $fingerprint;
    }

    public function has(): bool
    {
        return null !== $this->fingerprint;
    }

    public function take(): ?PromptFingerprint
    {
        $taken = $this->fingerprint;
        $this->fingerprint = null;

        return $taken;
    }

    public function reset(): void
    {
        $this->fingerprint = null;
    }
}

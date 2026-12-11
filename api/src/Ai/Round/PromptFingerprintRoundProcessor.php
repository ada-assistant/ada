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

namespace App\Ai\Round;

use App\Ai\Debug\PromptFingerprint;
use App\Ai\Debug\PromptFingerprintCollector;
use App\Ai\Round\Attribute\AsRoundProcessor;
use App\Ai\Subagent\SubagentScope;
use Symfony\AI\Platform\Tool\Tool;

/**
 * Read-only, and last in the chain (-90): fingerprints the prompt exactly as the earlier
 * processors leave it — gated, skill-ordered, budget-trimmed — i.e. what actually goes on the
 * wire. A delegated sub-task is skipped: it runs its own Agent::call() with its own system
 * message, and its fingerprint would otherwise be mistaken for the parent turn's.
 */
#[AsRoundProcessor(priority: -90)]
final readonly class PromptFingerprintRoundProcessor implements RoundProcessorInterface
{
    public function __construct(
        private PromptFingerprintCollector $collector,
        private SubagentScope $scope,
    ) {
    }

    public function process(Round $round): void
    {
        if ($this->scope->isActive() || $this->collector->has()) {
            return;
        }

        /** @var list<Tool> $tools */
        $tools = array_values($round->getOptions()['tools'] ?? []);

        $this->collector->record(PromptFingerprint::fromRound($round->getMessageBag(), $tools));
    }
}

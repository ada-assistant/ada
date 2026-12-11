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

use Symfony\AI\Platform\Message\MessageBag;

/**
 * One round of Symfony\AI\Agent\Execution\Runner's tool-calling loop, as seen from
 * RoundAwarePlatform::invoke() — the only per-round extension point left since ai-agent 0.13
 * removed Toolbox\AgentProcessor (see RoundAwarePlatform's docblock).
 *
 * Deliberately no setMessageBag(): the Runner holds its own reference to the bag and keeps
 * appending to it across rounds, so a processor must mutate it in place
 * (MessageBag::replace()/add()/prepend()) rather than swap it for a new instance — see
 * App\Ai\Round\ContextBudgetRoundProcessor for the one processor that elides content.
 */
final class Round
{
    /**
     * @param array<string, mixed> $options
     */
    public function __construct(
        private readonly string $model,
        private readonly MessageBag $messageBag,
        private array $options = [],
    ) {
    }

    public function getModel(): string
    {
        return $this->model;
    }

    public function getMessageBag(): MessageBag
    {
        return $this->messageBag;
    }

    /**
     * @return array<string, mixed>
     */
    public function getOptions(): array
    {
        return $this->options;
    }

    /**
     * @param array<string, mixed> $options
     */
    public function setOptions(array $options): void
    {
        $this->options = $options;
    }
}

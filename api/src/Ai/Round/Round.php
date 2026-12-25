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
use Symfony\AI\Platform\Tool\Tool;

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
    public const string NO_TOOL_CALL = 'none';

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

    /**
     * Keeps the tools $keep accepts. Left with none, the key goes too: an empty array is serialized into the
     * request body verbatim by the generic ModelClient, and strict providers answer that with a 400.
     *
     * @param callable(Tool): bool $keep
     */
    public function filterTools(callable $keep): void
    {
        $tools = $this->options['tools'] ?? null;
        if (!\is_array($tools) || [] === $tools) {
            return;
        }

        $kept = array_values(array_filter($tools, $keep));
        if ([] === $kept) {
            $this->withoutTools();

            return;
        }

        $this->options['tools'] = $kept;
    }

    public function withoutTools(): void
    {
        unset($this->options['tools'], $this->options['tool_choice']);
    }

    /**
     * Asks for an answer without taking the schemas away: the tools are the head of the prompt a
     * provider caches on, so removing them mid-turn re-reads the whole request, history included.
     * "none" is the shared vocabulary, each App\Ai\Platform\Dialect translates it.
     */
    public function forbidToolCalls(): void
    {
        if (isset($this->options['tools'])) {
            $this->options['tool_choice'] = self::NO_TOOL_CALL;
        }
    }
}

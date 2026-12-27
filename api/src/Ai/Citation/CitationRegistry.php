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

namespace App\Ai\Citation;

use App\Ai\Streaming\TurnStepCollector;
use Symfony\Contracts\Service\ResetInterface;

/**
 * Numbers the sources of one turn (1, 2, 3…) as the tools hand them to the model, so the answer
 * can cite them as "[n]" and the UI can match each marker with its source. A reference keeps its
 * number for the whole turn, whichever tool met it first. Request-scoped; AssistantStreamer
 * resets it at the start of every turn and attempt, then hands it the sources of the replayed
 * tool rounds: the model still reads their "[n]", so a new source is numbered after them.
 *
 * @phpstan-type Carried array{index: int, reference: string, name: string, host: string}
 */
class CitationRegistry implements ResetInterface
{
    /** @var array<string, int> */
    private array $numbers = [];

    /** @var array<string, true> */
    private array $fresh = [];

    /** @var array<int, Carried> */
    private array $carried = [];

    public function __construct(private readonly ?TurnStepCollector $steps = null)
    {
    }

    public function register(string $reference): int
    {
        // every tool cites through here while its call runs: the step learns which sites it brought back
        $this->steps?->attachLink($reference);

        $this->fresh[$reference] = true;

        return $this->numbers[$reference] ??= ([] === $this->numbers ? 0 : max($this->numbers)) + 1;
    }

    /**
     * @param list<Carried> $sources what earlier turns numbered, as their replayed results still show it
     */
    public function carry(array $sources): void
    {
        foreach ($sources as $source) {
            // two turns folded apart may have given one number to two sources: the first read keeps it
            if (isset($this->carried[$source['index']]) || isset($this->numbers[$source['reference']])) {
                continue;
            }
            $this->numbers[$source['reference']] = $source['index'];
            $this->carried[$source['index']] = $source;
        }
    }

    /**
     * @return array<int, Carried>
     */
    public function carried(): array
    {
        return $this->carried;
    }

    // numbered by a tool of this turn, a carried one it read again included
    public function isFresh(string $reference): bool
    {
        return isset($this->fresh[$reference]);
    }

    /**
     * The marker the model is told to cite, e.g. "[2]".
     */
    public function ref(string $reference): string
    {
        return '['.$this->register($reference).']';
    }

    public function indexOf(string $reference): ?int
    {
        return $this->numbers[$reference] ?? null;
    }

    public function reset(): void
    {
        $this->numbers = [];
        $this->fresh = [];
        $this->carried = [];
    }
}

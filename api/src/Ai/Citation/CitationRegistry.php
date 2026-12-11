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
 * resets it at the start of every turn and attempt.
 */
class CitationRegistry implements ResetInterface
{
    /** @var array<string, int> */
    private array $numbers = [];

    public function __construct(private readonly ?TurnStepCollector $steps = null)
    {
    }

    public function register(string $reference): int
    {
        // every tool cites through here while its call runs: the step learns which sites it brought back
        $this->steps?->attachLink($reference);

        return $this->numbers[$reference] ??= \count($this->numbers) + 1;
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
    }
}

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

namespace App\Ai\Streaming;

/**
 * `text` is the model's answer for the turn — everything it wrote *after* its last tool call.
 * A tool-call turn also emits a preamble ("let me check the weather…") before each call; those
 * are kept separately in `preambles` since they are narration, not the deliverable (a scheduled
 * task's output, or a persisted chat message, must be the answer alone).
 */
final readonly class StreamedAssistantResult
{
    /**
     * @param list<array{name: string, reference: string, snippet: string, index: int, host: string}>                                                                 $sources
     * @param list<string>                                                                                                                                            $preambles     text emitted before each tool call, oldest first
     * @param int                                                                                                                                                     $cachedTokens  prompt tokens the backend served from its KV cache
     * @param list<array{tool: string, detail: string|null, started_at: string, ended_at: string|null, ok: bool|null, media?: list<array{id: string, kind: string}>}> $steps
     * @param int|null                                                                                                                                                $durationMs    from the start of the turn to its final answer
     * @param int                                                                                                                                                     $contextTokens prompt + completion of the turn's last request, 0 when the backend reported none
     */
    public function __construct(
        public string $text,
        public int $promptTokens = 0,
        public int $completionTokens = 0,
        public array $sources = [],
        public string $reasoning = '',
        public array $preambles = [],
        public ?string $finishReason = null,
        public int $cachedTokens = 0,
        public ?string $tierName = null,
        public ?string $reasoningMode = null,
        public array $steps = [],
        public ?int $durationMs = null,
        public int $contextTokens = 0,
        /** @var list<array{calls: list<array{id: string, name: string, arguments: array<string, mixed>, signature?: string}>, results: list<array{id: string, content: string}>}> the tool rounds of the turn, for a later turn to replay */
        public array $toolRounds = [],
        /** @var list<array{index: int, reference: string, name: string, host: string}> every source the tools of the turn numbered, cited or not */
        public array $toolSources = [],
    ) {
    }

    /**
     * Share of the prompt the backend did not have to re-prefill. On llama.cpp this is the single
     * number that says whether the prefix stayed stable: it should sit near 1.0 on every turn but
     * the first, and only fall back when a working-memory fold rewrites the system message.
     */
    public function cacheHitRatio(): float
    {
        return $this->promptTokens > 0 ? round($this->cachedTokens / $this->promptTokens, 3) : 0.0;
    }

    public function withText(string $text): self
    {
        return new self($text, $this->promptTokens, $this->completionTokens, $this->sources, $this->reasoning, $this->preambles, $this->finishReason, $this->cachedTokens, $this->tierName, $this->reasoningMode, $this->steps, $this->durationMs, $this->contextTokens, $this->toolRounds, $this->toolSources);
    }

    // the last thing the turn did before its final text was this tool: whatever it wrote after is a closing remark
    public function endedWithTool(string $tool): bool
    {
        $calls = TurnStepCollector::toolCalls($this->steps);

        return [] !== $calls && $tool === $calls[array_key_last($calls)]['tool'];
    }

    public function hasReasoning(): bool
    {
        return '' !== $this->reasoning;
    }

    public function hasSources(): bool
    {
        return [] !== $this->sources;
    }
}

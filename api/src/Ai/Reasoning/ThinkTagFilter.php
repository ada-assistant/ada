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

namespace App\Ai\Reasoning;

/**
 * Splits a model's inline `<think>…</think>` block out of its visible answer.
 *
 * The vendor SSE parser only recognises the `reasoning_content`/`reasoning` delta fields, so a
 * model that wraps its chain of thought in tags *inside* `content` (vLLM, Ollama and most
 * self-hosted reasoning models) would have that trace streamed and persisted as the answer.
 * This is a streaming state machine: it is fed each text delta and reports which part of it is
 * visible text and which part is reasoning.
 *
 * States, in the only order they can occur:
 *  - Detecting: buffers the head of the stream while it is still an ambiguous prefix of an
 *    opening tag. A normal answer resolves on its first non-`<` byte and never buffers again.
 *  - Thinking: routes to reasoning, holding back a short tail in case a closing tag is split
 *    between two deltas.
 *  - Passthrough: verbatim text.
 */
final class ThinkTagFilter
{
    private const int STATE_DETECTING = 0;
    private const int STATE_THINKING = 1;
    private const int STATE_PASSTHROUGH = 2;

    // tags are ASCII, so byte-level matching is safe on UTF-8 input and never splits a codepoint
    private const array OPENERS = ['<think>', '<thinking>', '<|begin_of_thinking|>'];

    /** any closer ends any opener: models are not consistent about pairing them */
    private const array CLOSERS = ['</think>', '</thinking>', '<|end_of_thinking|>', '<|end_thinking|>'];

    private const string WHITESPACE = " \t\r\n";

    // only bounds the pathological all-whitespace opening; real prose resolves on its first byte
    private const int MAX_LEADING_WHITESPACE = 16;

    private int $state = self::STATE_DETECTING;
    private string $buffer = '';

    /**
     * @return array{text: string, reasoning: string}
     */
    public function push(string $chunk): array
    {
        $out = ['text' => '', 'reasoning' => ''];

        if ('' === $chunk) {
            return $out;
        }

        if (self::STATE_DETECTING === $this->state) {
            $this->buffer .= $chunk;

            $resolved = $this->resolveOpener();
            if (null === $resolved) {
                return $out;
            }

            $chunk = $resolved;
        }

        if (self::STATE_PASSTHROUGH === $this->state) {
            $out['text'] = $chunk;

            return $out;
        }

        return $this->consumeThinking($chunk);
    }

    /**
     * Flushes whatever is still held back. An opener that never completed was literal text; an
     * unterminated `<think>` makes the whole block reasoning.
     *
     * @return array{text: string, reasoning: string}
     */
    public function finish(): array
    {
        $out = ['text' => '', 'reasoning' => ''];

        if (self::STATE_DETECTING === $this->state) {
            $out['text'] = $this->buffer;
        } elseif (self::STATE_THINKING === $this->state) {
            $out['reasoning'] = $this->buffer;
        }

        $this->buffer = '';

        return $out;
    }

    /** re-arms the filter: each tool-call round is a fresh completion that may reopen a think block */
    public function reset(): void
    {
        $this->state = self::STATE_DETECTING;
        $this->buffer = '';
    }

    /** what a finished completion says once its inline reasoning is set aside */
    public static function answerOf(string $text): string
    {
        return trim(self::splitCompleteText(trim($text))['text']);
    }

    /**
     * One-shot split of an already-complete response (see App\Ai\Tier\OneShotLlm).
     *
     * @return array{text: string, reasoning: string}
     */
    public static function splitCompleteText(string $text): array
    {
        $filter = new self();
        $pushed = $filter->push($text);
        $flushed = $filter->finish();

        return [
            'text' => $pushed['text'].$flushed['text'],
            'reasoning' => $pushed['reasoning'].$flushed['reasoning'],
        ];
    }

    /**
     * @return string|null the leftover to hand to the state it just switched to, or null while
     *                     the buffered head is still an ambiguous opening-tag prefix
     */
    private function resolveOpener(): ?string
    {
        $buffer = $this->buffer;
        $offset = strspn($buffer, self::WHITESPACE);

        if ($offset > self::MAX_LEADING_WHITESPACE) {
            return $this->passthrough($buffer);
        }

        // still nothing but whitespace: the first real byte decides
        if ($offset === \strlen($buffer)) {
            return null;
        }

        $head = substr($buffer, $offset);

        foreach (self::OPENERS as $opener) {
            if (0 === strncasecmp($head, $opener, \strlen($opener))) {
                $this->state = self::STATE_THINKING;
                $this->buffer = '';

                // the whitespace ahead of the tag belongs to the block, not to the answer
                return substr($head, \strlen($opener));
            }
        }

        foreach (self::OPENERS as $opener) {
            if (\strlen($head) < \strlen($opener) && 0 === strncasecmp($head, $opener, \strlen($head))) {
                return null;
            }
        }

        return $this->passthrough($buffer);
    }

    private function passthrough(string $buffered): string
    {
        $this->state = self::STATE_PASSTHROUGH;
        $this->buffer = '';

        return $buffered;
    }

    /**
     * @return array{text: string, reasoning: string}
     */
    private function consumeThinking(string $chunk): array
    {
        $out = ['text' => '', 'reasoning' => ''];

        $this->buffer .= $chunk;

        $position = null;
        $closerLength = 0;
        foreach (self::CLOSERS as $closer) {
            $found = stripos($this->buffer, $closer);
            if (false !== $found && (null === $position || $found < $position)) {
                $position = $found;
                $closerLength = \strlen($closer);
            }
        }

        if (null !== $position) {
            $out['reasoning'] = substr($this->buffer, 0, $position);
            $rest = substr($this->buffer, $position + $closerLength);
            // models either glue the answer onto the tag or separate it with a blank-line run
            $out['text'] = ltrim($rest, self::WHITESPACE);

            $this->state = self::STATE_PASSTHROUGH;
            $this->buffer = '';

            return $out;
        }

        // hold back enough for a closing tag split across deltas
        $flushable = \strlen($this->buffer) - (self::maxCloserLength() - 1);
        if ($flushable > 0) {
            $out['reasoning'] = substr($this->buffer, 0, $flushable);
            $this->buffer = substr($this->buffer, $flushable);
        }

        return $out;
    }

    private static function maxCloserLength(): int
    {
        return max(array_map(strlen(...), self::CLOSERS));
    }
}

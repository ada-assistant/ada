<?php

declare(strict_types=1);

namespace Ada\Cli\Tui\Prompt;

use Ada\Cli\Tui\TerminalText;
use Symfony\Component\Tui\Input\Key;
use Symfony\Component\Tui\Input\KeyParser;
use Symfony\Component\Tui\Style\Style;
use Symfony\Component\Tui\Terminal\ProgramStatus\ProgramBlockKind;

/**
 * One or several clarifying questions. Several render a tab bar above the option list — one segment
 * per question, the current one bold and underlined, answered ones checked — navigable with ←/→;
 * answering one moves to the next unanswered tab, in either order. A lone question renders without
 * the bar.
 */
final class QuestionBatchPrompt implements PromptInterface, ReactsToCancel
{
    private const string OTHER_VALUE = '__other__';

    /** @var list<string|null> one slot per question, null until that tab is answered */
    private array $answers;

    /** @var list<bool> whether that answer was typed rather than picked */
    private array $typed;

    private int $index = 0;

    /**
     * @param list<array{question: string, options: list<string>, allow_other: bool}> $questions
     * @param \Closure(list<array{answer: string, other: bool}>): void                $onFinished receives the answers, in question order
     * @param \Closure(): void                                                        $onCancel   Escape: nothing was answered
     */
    public function __construct(
        private readonly array $questions,
        private readonly \Closure $onFinished,
        private readonly \Closure $onCancel,
    ) {
        $this->answers = array_fill(0, \count($questions), null);
        $this->typed = array_fill(0, \count($questions), false);
    }

    public function header(): string
    {
        return '❓ '.TerminalText::sanitize($this->questions[$this->index]['question']);
    }

    public function headerStyle(): Style
    {
        return (new Style())->withBold();
    }

    public function tabBar(): ?string
    {
        if (\count($this->questions) < 2) {
            return null;
        }

        $segments = [];
        foreach ($this->questions as $i => $question) {
            $label = $this->tabLabel($question['question'], $i);

            $segments[] = match (true) {
                $i === $this->index => (new Style())->withBold()->withUnderline()->apply($label),
                null !== $this->answers[$i] => (new Style())->withDim()->apply('✓ '.$label),
                default => (new Style())->withDim()->apply($label),
            };
        }

        return implode('   ', $segments);
    }

    public function items(): array
    {
        $question = $this->questions[$this->index];
        $items = array_map(
            static fn (string $option): array => ['value' => $option, 'label' => $option],
            $question['options'],
        );

        if ($question['allow_other']) {
            $items[] = ['value' => self::OTHER_VALUE, 'label' => 'Other…'];
        }

        return $items;
    }

    /**
     * Revisiting a tab re-selects its own answer, so the previous pick is not lost.
     */
    public function selectedIndex(): ?int
    {
        $answer = $this->answers[$this->index];
        if (null === $answer) {
            return null;
        }

        foreach ($this->items() as $i => $item) {
            if ($item['value'] === $answer || $item['label'] === $answer) {
                return $i;
            }
        }

        return null;
    }

    public function status(): string
    {
        return \count($this->questions) > 1
            ? 'waiting for your answers — ← → to switch questions, Enter to answer'
            : 'waiting for your answer — see the prompt below';
    }

    /**
     * @return array{title: string, body: string, kind: ProgramBlockKind}
     */
    public function notification(): array
    {
        return ['kind' => ProgramBlockKind::Question, 'title' => 'Ada — question', 'body' => $this->questions[$this->index]['question']];
    }

    public function isCancellable(): bool
    {
        return true;
    }

    public function onCancel(): void
    {
        ($this->onCancel)();
    }

    public function onSelect(string $value, string $label): PromptStep
    {
        if (self::OTHER_VALUE === $value) {
            return PromptStep::freeText('Type your answer');
        }

        return $this->answer($label, false);
    }

    public function onFreeText(string $text): PromptStep
    {
        return $this->answer($text, true);
    }

    /**
     * Left/Right switch the tab, only while there are several; with one question they page the
     * option list as usual.
     */
    public function onKey(string $data, KeyParser $parser): bool
    {
        $count = \count($this->questions);
        if ($count < 2) {
            return false;
        }

        if ($parser->matches($data, Key::LEFT)) {
            $this->index = ($this->index - 1 + $count) % $count;

            return true;
        }

        if ($parser->matches($data, Key::RIGHT)) {
            $this->index = ($this->index + 1) % $count;

            return true;
        }

        return false;
    }

    private function answer(string $answer, bool $typed): PromptStep
    {
        $this->answers[$this->index] = $answer;
        $this->typed[$this->index] = $typed;

        $count = \count($this->questions);
        for ($offset = 1; $offset <= $count; ++$offset) {
            $i = ($this->index + $offset) % $count;
            if (null === $this->answers[$i]) {
                $this->index = $i;

                return PromptStep::continue();
            }
        }

        $result = [];
        foreach ($this->answers as $i => $a) {
            $result[] = ['answer' => (string) $a, 'other' => $this->typed[$i]];
        }
        ($this->onFinished)($result);

        return PromptStep::finished();
    }

    private function tabLabel(string $question, int $index): string
    {
        $sanitized = TerminalText::sanitize($question);
        $short = mb_strlen($sanitized) > 20 ? mb_substr($sanitized, 0, 20).'…' : $sanitized;

        return \sprintf('%d. %s', $index + 1, $short);
    }
}

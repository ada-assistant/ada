<?php

declare(strict_types=1);

namespace Ada\Cli\Tui\Question;

use Ada\Cli\Session\ChatSessionInterface;
use Ada\Cli\Tui\Prompt\PromptController;
use Ada\Cli\Tui\Prompt\QuestionBatchPrompt;
use Ada\Cli\Tui\Transcript\Transcript;

/**
 * The `ask_user` questions: an answer would start a new turn, so the prompt waits for the turn that
 * asked to be over, and the answers go back as an ordinary user message.
 */
final class QuestionController
{
    /** @var list<array{question: string, options: list<string>, allow_other: bool}>|null asked during a turn still running */
    private ?array $held = null;

    /**
     * @param \Closure(): ?ChatSessionInterface $session
     * @param \Closure(): bool                  $turnInFlight
     * @param \Closure(string): void            $submit       sends the answers as the next message
     */
    public function __construct(
        private readonly PromptController $prompts,
        private readonly Transcript $transcript,
        private readonly \Closure $session,
        private readonly \Closure $turnInFlight,
        private readonly \Closure $submit,
    ) {
    }

    /**
     * @param array<string, mixed> $event a `cli.question`
     */
    public function onQuestion(array $event): void
    {
        /** @var list<array{question: string, options: list<string>, allow_other: bool}> $questions */
        $questions = \is_array($event['questions'] ?? null) ? $event['questions'] : [];
        if ([] === $questions) {
            return;
        }

        $this->show($questions);
    }

    /**
     * @param list<array{question: string, options: list<string>, allow_other: bool}> $questions
     */
    public function show(array $questions): void
    {
        if (($this->turnInFlight)()) {
            $this->held = $questions;

            return;
        }

        $this->prompts->enqueue(new QuestionBatchPrompt(
            $questions,
            function (array $answers) use ($questions): void {
                ($this->session)()?->dismissQuestion();
                ($this->submit)($this->formatAnswers($questions, $answers));
            },
            function (): void {
                ($this->session)()?->dismissQuestion();
                $this->transcript->addSystem('_Question dismissed — answer in your own words when you like._');
            },
        ));
    }

    public function showHeld(): void
    {
        if (null === $this->held) {
            return;
        }

        $questions = $this->held;
        $this->held = null;
        $this->show($questions);
    }

    public function forget(): void
    {
        $this->held = null;
        ($this->session)()?->dismissQuestion();
    }

    /**
     * @param list<array{question: string, options: list<string>, allow_other: bool}> $questions
     * @param list<array{answer: string, other: bool}>                                $answers
     */
    private function formatAnswers(array $questions, array $answers): string
    {
        $lines = ['Answers to your questions:'];
        foreach ($questions as $i => $question) {
            $answer = $answers[$i];
            $lines[] = \sprintf('%d. %s — %s%s', $i + 1, $question['question'], $answer['other'] ? 'Other: ' : '', $answer['answer']);
        }

        return implode("\n", $lines);
    }
}

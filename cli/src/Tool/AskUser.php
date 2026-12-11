<?php

declare(strict_types=1);

namespace Ada\Cli\Tool;

use Ada\Cli\Mcp\ConversationHandle;
use Ada\Cli\Mcp\PendingQuestion;
use Ada\Cli\Tui\TerminalText;

/**
 * `ask_user` — read-only, and non-blocking on purpose: the server has one `chat` consumer, so a
 * worker waiting on a human would stall every other user's turn. The tool returns at once, the CLI
 * shows the questions when the turn ends, and the answers go back as the next user message.
 *
 * @phpstan-import-type Question from PendingQuestion
 */
final class AskUser implements LocalToolInterface
{
    private const int MAX_QUESTIONS = 4;
    private const int MAX_OPTIONS = 6;

    public function __construct(
        private readonly PendingQuestion $pending,
        private readonly ConversationHandle $conversation,
    ) {
    }

    public function name(): string
    {
        return 'ask_user';
    }

    public function title(): string
    {
        return 'Ask the user';
    }

    public function description(): string
    {
        return 'Asks the user one to four questions when a choice changes the result and cannot be guessed. '
            .'Returns at once: stop there, the answers arrive as the next user message.';
    }

    public function readOnly(): bool
    {
        return true;
    }

    public function inputSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'questions' => [
                    'type' => 'array',
                    'minItems' => 1,
                    'maxItems' => self::MAX_QUESTIONS,
                    'description' => 'The questions, in the order they are shown.',
                    'items' => [
                        'type' => 'object',
                        'properties' => [
                            'question' => ['type' => 'string', 'description' => 'One precise question.'],
                            'options' => [
                                'type' => 'array',
                                'maxItems' => self::MAX_OPTIONS,
                                'items' => ['type' => 'string'],
                                'description' => 'The suggested answers; omit for a free-text answer.',
                            ],
                            'allow_other' => ['type' => 'boolean', 'description' => 'Let the user type another answer (default true).'],
                        ],
                        'required' => ['question'],
                    ],
                ],
            ],
            'required' => ['questions'],
        ];
    }

    public function call(array $arguments): string
    {
        $questions = $this->normalize($arguments['questions'] ?? null);
        $this->pending->ask($this->conversation->require(), $questions);

        return ToolOutput::encode([
            'status' => 'asked',
            'questions' => \count($questions),
            'note' => 'The question is shown to the user. Stop here and wait for their reply; it arrives as the next user message.',
        ]);
    }

    /**
     * @return list<Question>
     */
    private function normalize(mixed $raw): array
    {
        if (!\is_array($raw) || [] === $raw || \count($raw) > self::MAX_QUESTIONS) {
            throw ToolCallException::because(\sprintf('"questions" must hold between 1 and %d questions.', self::MAX_QUESTIONS));
        }

        $questions = [];
        foreach (array_values($raw) as $i => $item) {
            $text = \is_array($item) && \is_string($item['question'] ?? null) ? trim(TerminalText::sanitize($item['question'])) : '';
            if ('' === $text) {
                throw ToolCallException::because(\sprintf('Question %d has no "question" text.', $i + 1));
            }

            $options = $item['options'] ?? [];
            if (!\is_array($options) || \count($options) > self::MAX_OPTIONS) {
                throw ToolCallException::because(\sprintf('Question %d: "options" must be a list of at most %d strings.', $i + 1, self::MAX_OPTIONS));
            }
            $labels = [];
            foreach ($options as $option) {
                $label = \is_string($option) ? trim(TerminalText::sanitize($option)) : '';
                if ('' === $label) {
                    throw ToolCallException::because(\sprintf('Question %d: every option must be a non-empty string.', $i + 1));
                }
                $labels[] = $label;
            }

            $questions[] = [
                'question' => $text,
                'options' => $labels,
                // without options the free-text entry is the only way to answer
                'allow_other' => [] === $labels || false !== ($item['allow_other'] ?? true),
            ];
        }

        return $questions;
    }
}

<?php

declare(strict_types=1);

namespace Ada\Cli\Tool;

use Ada\Cli\Mcp\ConversationHandle;
use Ada\Cli\Mcp\PendingPlan;
use Ada\Cli\Tui\TerminalText;

/**
 * `plan_propose` — read-only and non-blocking like `ask_user`: it returns at once, the CLI shows the
 * plan when the turn ends, and the decision goes back as the next user message.
 */
final class PlanPropose implements LocalToolInterface
{
    private const int MAX_LENGTH = 20000;

    public function __construct(
        private readonly PendingPlan $pending,
        private readonly ConversationHandle $conversation,
    ) {
    }

    public function name(): string
    {
        return 'plan_propose';
    }

    public function title(): string
    {
        return 'Propose a plan';
    }

    public function description(): string
    {
        return 'Shows the user a plan, in Markdown, for approval before any change is made. '
            .'Returns at once: stop there, the decision arrives as the next user message.';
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
                'plan' => ['type' => 'string', 'description' => 'The plan in Markdown: what will change, file by file, and in which order.'],
            ],
            'required' => ['plan'],
        ];
    }

    public function call(array $arguments): string
    {
        $plan = \is_string($arguments['plan'] ?? null) ? trim(TerminalText::sanitize($arguments['plan'])) : '';
        if ('' === $plan) {
            throw ToolCallException::because('"plan" must be a non-empty Markdown text.');
        }
        if (mb_strlen($plan) > self::MAX_LENGTH) {
            throw ToolCallException::because(\sprintf('"plan" is too long (at most %d characters): shorten it.', self::MAX_LENGTH));
        }

        $this->pending->propose($this->conversation->require(), $plan);

        return ToolOutput::encode([
            'status' => 'proposed',
            'note' => 'The plan is shown to the user. Stop here and wait: their decision arrives as the next user message.',
        ]);
    }
}

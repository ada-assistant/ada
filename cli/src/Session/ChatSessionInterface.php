<?php

declare(strict_types=1);

namespace Ada\Cli\Session;

use Ada\Cli\Agent\Attachment;
use Ada\Cli\Api\Dto\ConversationSnapshot;
use Ada\Cli\Api\Dto\ConversationSummary;
use Ada\Cli\Api\Dto\MeInfo;
use Ada\Cli\Api\Dto\SessionInfo;
use Ada\Cli\Api\Dto\Tier;
use Ada\Cli\Mcp\ToolCallReport;

/**
 * What the TUI and the print mode consume of a connected session — ChatSession is the real one, the
 * tests drive the screen through a fake.
 */
interface ChatSessionInterface
{
    /**
     * @param callable(array<string, mixed>): void $listener
     */
    public function onEvent(callable $listener): void;

    /**
     * Called around every local tool call: once as it starts (before it runs), once as it ends.
     *
     * @param callable(ToolCallReport): void $listener
     */
    public function onToolCall(callable $listener): void;

    public function announce(): SessionInfo;

    /**
     * @return list<Tier>
     */
    public function tiers(): array;

    /**
     * @param list<Attachment> $attachments
     */
    public function startConversation(string $message, ?string $tier = null, ?string $reasoning = null, array $attachments = []): ConversationSnapshot;

    public function resumeConversation(string $uuid): ConversationSnapshot;

    /**
     * The open conversation as the server has it now — to catch up on what the stream missed.
     */
    public function refreshConversation(): ConversationSnapshot;

    /**
     * @return list<ConversationSummary> this device's conversations, most recent first
     */
    public function recentConversations(int $limit = 20): array;

    /**
     * The conversation `ada --continue` reopens: the most recent one this device started in this
     * folder, null when there is none.
     */
    public function resumeLatestConversation(): ?ConversationSnapshot;

    /**
     * What names this folder in a conversation's `workspace`: a hash, the path stays here.
     */
    public function workspaceKey(): ?string;

    public function me(): MeInfo;

    public function currentConversation(): ?ConversationSnapshot;

    /**
     * @param list<Attachment> $attachments
     */
    public function sendMessage(string $message, ?string $tier = null, ?string $reasoning = null, array $attachments = []): void;

    public function stopStreaming(): void;

    /**
     * Lets the web app list and read the open conversation, or takes that back. A terminal
     * conversation is the terminal's until then.
     */
    public function shareWithWeb(bool $visible): bool;

    public function isSharedWithWeb(): bool;

    /**
     * Folds the older messages of the open conversation into its summary. Never blocks: the outcome
     * comes through pump() as `cli.compacted {folded}` or `cli.compact_failed {message}`.
     */
    public function compact(): void;

    /**
     * @param array<string, mixed> $arguments
     * @param bool                 $resubmit  have the server re-run the turn after a denial too — for `ada -p`, which cannot ask again
     */
    public function decideApproval(int $approvalId, string $toolName, array $arguments, bool $approve, bool $remember, bool $resubmit = false): void;

    /**
     * The questions of `ask_user` the user has not answered yet, for the open conversation.
     *
     * @return list<array{question: string, options: list<string>, allow_other: bool}>|null
     */
    public function pendingQuestion(): ?array;

    public function dismissQuestion(): void;

    /**
     * The plan of `plan_propose` the user has not decided on yet, for the open conversation.
     */
    public function pendingPlan(): ?string;

    public function dismissPlan(): void;

    /**
     * The task list of `todo_write` for the open conversation.
     *
     * @return list<array{content: string, status: 'pending'|'in_progress'|'done'}>
     */
    public function todos(): array;

    public function endSession(): void;

    public function pump(): void;

    public function close(): void;
}

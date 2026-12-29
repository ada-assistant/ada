<?php

declare(strict_types=1);

namespace Ada\Cli\Mcp;

use Ada\Cli\Agent\NestedInstructions;
use Ada\Cli\Hook\Hooks;
use Ada\Cli\Policy\ApprovalLedger;
use Ada\Cli\Policy\AuditDecision;
use Ada\Cli\Policy\AuditLog;
use Ada\Cli\Policy\LocalPolicy;
use Ada\Cli\Policy\PathRefusedException;
use Ada\Cli\Tool\LocalToolInterface;
use Ada\Cli\Tool\StreamingToolInterface;
use Ada\Cli\Tool\ToolCallException;
use Ada\Cli\Tool\Undo\TurnSnapshots;
use Ada\Cli\Tool\Undo\UndoableToolInterface;

/**
 * The part of `tools/call` that has nothing to do with JSON-RPC framing: resolve the tool, run it
 * past LocalPolicy (the CLI's own, non-negotiable last word), execute it, and leave a trail
 * in the AuditLog on every path, including a refusal. Separated from LocalToolServer so this
 * whole pipeline is testable without constructing a single raw JSON-RPC message.
 */
final readonly class ToolCallHandler
{
    /** read-only, yet they drive the user's screen or wait for the user: nobody is there in a sub-task */
    private const array NOT_IN_A_SUBTASK = ['ask_user', 'todo_write', 'plan_propose'];

    public function __construct(
        private ToolRegistry $registry,
        private LocalPolicy $localPolicy,
        private AuditLog $auditLog,
        private ConversationHandle $conversation,
        private ToolCallObserver $observer = new ToolCallObserver(),
        private ?TurnSnapshots $snapshots = null,
        // this process's own id (X-Ada-Session): a call that names another is not for us
        private ?string $sessionId = null,
        private ?NestedInstructions $instructions = null,
        private ?Hooks $hooks = null,
        private CallDeadline $deadline = new CallDeadline(),
    ) {
    }

    /**
     * $forSession, $forConversation and $serverTimeout come from the call's `_meta` (absent from an older server): the
     * server's routing is not trusted, so a call addressed to another process or conversation is refused
     * before anything runs.
     *
     * @param array<string, mixed> $arguments
     */
    public function handle(string $toolName, array $arguments, ?string $forSession = null, ?string $forConversation = null, bool $inSubtask = false, ?int $serverTimeout = null): ToolCallResult
    {
        $this->deadline->start($serverTimeout, $arguments);
        $ownConversation = $this->conversation->uuid();
        if ((null !== $forSession && null !== $this->sessionId && $forSession !== $this->sessionId)
            || (null !== $forConversation && null !== $ownConversation && $forConversation !== $ownConversation)) {
            $this->auditLog->record($forConversation ?? $ownConversation ?? 'unknown', $toolName, ApprovalLedger::fingerprint($arguments), AuditDecision::RefusedPolicy, 0.0, ToolCallSummary::describe($arguments), $this->sessionId);

            return new ToolCallResult('This call is addressed to another ada session or conversation: refused.', isError: true);
        }

        $tool = $this->registry->find($toolName);
        if (null === $tool) {
            return new ToolCallResult(\sprintf('Unknown tool "%s".', $toolName), isError: true);
        }

        $conversationUuid = $forConversation ?? $this->conversation->require();
        $argumentsHash = ApprovalLedger::fingerprint($arguments);
        $target = ToolCallSummary::describe($arguments);
        $startedAt = microtime(true);

        // before anything runs: the UI paints this line while a long command is still executing
        $this->observer->notify(new ToolCallReport($toolName, $target, ToolCallPhase::Started, inSubtask: $inSubtask));

        // nobody answers in a sub-task: it reads, and that is all (the server filters too, this never trusts it)
        if ($inSubtask && (!$tool->readOnly() || \in_array($toolName, self::NOT_IN_A_SUBTASK, true))) {
            return $this->finish($conversationUuid, $toolName, $arguments, $argumentsHash, $target, $startedAt, AuditDecision::RefusedPolicy, new ToolCallResult('not available inside a delegated sub-task: report back, the main agent decides', isError: true), true);
        }

        // before the approval is spent: a hook that objects must not cost the user a second prompt
        $objection = $this->hooks?->before($toolName, $arguments);
        if (null !== $objection) {
            return $this->finish($conversationUuid, $toolName, $arguments, $argumentsHash, $target, $startedAt, AuditDecision::RefusedPolicy, new ToolCallResult($objection, isError: true), $inSubtask);
        }

        $refusal = $this->localPolicy->authorize($conversationUuid, $toolName, $tool->readOnly(), $arguments, $this->conversation->isPublic());
        if (null !== $refusal) {
            return $this->finish($conversationUuid, $toolName, $arguments, $argumentsHash, $target, $startedAt, $refusal->decision, new ToolCallResult($refusal->message, isError: true), $inSubtask);
        }

        $this->stageSnapshot($tool, $arguments);

        try {
            $output = $tool instanceof StreamingToolInterface
                ? $tool->callStreaming($arguments, fn (array $lines) => $this->observer->notify(new ToolCallReport($toolName, $target, ToolCallPhase::Progress, output: $lines, inSubtask: $inSubtask)))
                : $tool->call($arguments);
            $hookNote = null;
            if (null !== $this->hooks) {
                $rewrites = $this->hooks->mayChangeFilesAfter($toolName);
                $hookNote = $this->hooks->after($toolName, $arguments);
                if ($rewrites) {
                    $this->snapshots?->refreshStaged($this->hooks->contentOf(...));
                }
            }
            $this->snapshots?->commit();
            // a sub-task's context is thrown away: the instructions wait for the agent that keeps them
            $instructions = $inSubtask ? null : $this->instructions?->for($conversationUuid, $arguments);
            $note = implode("\n\n", array_filter([$hookNote, $instructions], static fn (?string $part): bool => null !== $part)) ?: null;

            return $this->finish($conversationUuid, $toolName, $arguments, $argumentsHash, $target, $startedAt, AuditDecision::Executed, new ToolCallResult($output, isError: false, note: $note), $inSubtask);
        } catch (PathRefusedException|ToolCallException $e) {
            $this->snapshots?->discard();

            return $this->finish($conversationUuid, $toolName, $arguments, $argumentsHash, $target, $startedAt, AuditDecision::Error, new ToolCallResult($e->getMessage(), isError: true), $inSubtask);
        } catch (\Throwable $e) {
            $this->snapshots?->discard();

            // whatever it was, the call may already have run: it must still be audited and answered
            return $this->finish($conversationUuid, $toolName, $arguments, $argumentsHash, $target, $startedAt, AuditDecision::Error, new ToolCallResult(\sprintf('The tool failed unexpectedly (%s: %s).', $e::class, $e->getMessage()), isError: true), $inSubtask);
        }
    }

    /**
     * @param array<string, mixed> $arguments
     */
    private function stageSnapshot(LocalToolInterface $tool, array $arguments): void
    {
        if (null === $this->snapshots) {
            return;
        }

        try {
            $entries = $tool instanceof UndoableToolInterface ? $tool->snapshot($arguments) : [];
        } catch (\Throwable) {
            // the call fails the same way and nothing is recorded; a tool that fails here
            // but would succeed is simply not undoable
            $entries = [];
        }

        $this->snapshots->stage($entries);
    }

    /**
     * The audit trail and the observer see every outcome, a refusal included.
     *
     * @param array<string, mixed> $arguments
     */
    private function finish(string $conversationUuid, string $toolName, array $arguments, string $argumentsHash, ?string $target, float $startedAt, AuditDecision $decision, ToolCallResult $result, bool $inSubtask = false): ToolCallResult
    {
        $elapsedMs = self::elapsedMs($startedAt);
        $this->auditLog->record($conversationUuid, $toolName, $argumentsHash, $decision, $elapsedMs, ToolCallSummary::auditTarget($arguments), $this->sessionId);
        $this->observer->notify(ToolCallReport::finished($toolName, $arguments, $result, $decision, $elapsedMs, $inSubtask));

        return $result;
    }

    private static function elapsedMs(float $startedAt): float
    {
        return (microtime(true) - $startedAt) * 1000;
    }
}

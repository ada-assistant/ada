<?php

declare(strict_types=1);

namespace Ada\Cli\Tui\Shell;

use Ada\Cli\Mcp\ConversationHandle;
use Ada\Cli\Mcp\ToolCallSummary;
use Ada\Cli\Policy\ApprovalLedger;
use Ada\Cli\Policy\AuditDecision;
use Ada\Cli\Policy\AuditLog;
use Ada\Cli\Policy\CommandClass;
use Ada\Cli\Policy\CommandClassifier;
use Ada\Cli\Policy\CommandPolicy;
use Ada\Cli\Policy\PathRefusedException;
use Ada\Cli\Tool\ShellRun;
use Ada\Cli\Tool\ToolCallException;

/**
 * `!command` typed in the chat: the person runs it themselves, so nobody is asked — but it runs
 * through the very ShellRun the model gets, under the same sandbox, deny list and refused patterns.
 * It is a comfort, never a way round the policy.
 */
final readonly class ShellPassthrough
{
    public const string TOOL = 'shell_passthrough';

    /**
     * @param bool $readOnly a read-only session only runs what the classifier proves harmless
     */
    public function __construct(
        private ShellRun $shell,
        private CommandPolicy $policy,
        private CommandClassifier $classifier,
        private AuditLog $auditLog,
        private ConversationHandle $conversation,
        private bool $readOnly,
        private ?string $sessionId = null,
    ) {
    }

    public function run(string $command, bool $network = false): ShellOutcome
    {
        $arguments = ['command' => $command, 'network' => $network];
        $startedAt = hrtime(true);

        $refusal = match (true) {
            !$this->policy->isAllowed($command) => 'This command is refused by the policy.',
            $this->readOnly && CommandClass::ReadOnly !== $this->classifier->classify($command) => 'This session is read-only: only a command proven to change nothing can run.',
            $this->readOnly && $network => 'This session is read-only: its shell has no network.',
            default => null,
        };
        if (null !== $refusal) {
            $this->audit($arguments, AuditDecision::RefusedPolicy, $startedAt);

            return new ShellOutcome($command, refusal: $refusal);
        }

        try {
            /** @var array{exit_code?: int|null, timed_out?: bool, stdout?: string, stderr?: string, truncated?: bool} $result */
            $result = json_decode($this->shell->call($arguments), true, flags: \JSON_THROW_ON_ERROR);
        } catch (ToolCallException|PathRefusedException|\JsonException $e) {
            $this->audit($arguments, AuditDecision::Error, $startedAt);

            return new ShellOutcome($command, refusal: $e->getMessage());
        }

        $this->audit($arguments, AuditDecision::Executed, $startedAt);

        return new ShellOutcome(
            $command,
            trim(rtrim((string) ($result['stdout'] ?? ''))."\n".rtrim((string) ($result['stderr'] ?? ''))),
            $result['exit_code'] ?? null,
            true === ($result['truncated'] ?? false),
            true === ($result['timed_out'] ?? false),
        );
    }

    /**
     * The command is logged like any tool call; its output never is.
     *
     * @param array<string, mixed> $arguments
     */
    private function audit(array $arguments, AuditDecision $decision, int $startedAt): void
    {
        $this->auditLog->record($this->conversation->uuid() ?? 'none', self::TOOL, ApprovalLedger::fingerprint($arguments), $decision, (hrtime(true) - $startedAt) / 1e6, ToolCallSummary::auditTarget($arguments), $this->sessionId);
    }
}

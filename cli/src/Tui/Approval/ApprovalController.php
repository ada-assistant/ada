<?php

declare(strict_types=1);

namespace Ada\Cli\Tui\Approval;

use Ada\Cli\Api\Dto\PendingApproval;
use Ada\Cli\Http\SessionRevokedException;
use Ada\Cli\Policy\ApprovalGate;
use Ada\Cli\Policy\GateOutcome;
use Ada\Cli\Policy\PermissionRule;
use Ada\Cli\Session\ChatSessionInterface;
use Ada\Cli\Session\ToolRuntime;
use Ada\Cli\Tui\ApprovalCard;
use Ada\Cli\Tui\Completion\Completion;
use Ada\Cli\Tui\Prompt\ApprovalChoice;
use Ada\Cli\Tui\Prompt\ApprovalPrompt;
use Ada\Cli\Tui\Prompt\PickerPrompt;
use Ada\Cli\Tui\Prompt\PromptController;
use Ada\Cli\Tui\TerminalText;
use Ada\Cli\Tui\Transcript\Transcript;

/**
 * An approval request from the server meets the local policy first (refused, covered by a remembered
 * rule, or asked of the human), then the decision goes back to the server. Also `/permissions`.
 */
final class ApprovalController
{
    private readonly ApprovalCard $card;
    private readonly ApprovalGate $gate;

    /**
     * @param \Closure(): ?ChatSessionInterface       $session
     * @param \Closure(): void                        $renderStatus
     * @param \Closure(SessionRevokedException): void $onRevoked
     */
    public function __construct(
        private readonly ToolRuntime $runtime,
        private readonly PromptController $prompts,
        private readonly Completion $completion,
        private readonly Transcript $transcript,
        private readonly \Closure $session,
        private readonly \Closure $renderStatus,
        private readonly \Closure $onRevoked,
        bool $color = true,
    ) {
        $this->card = new ApprovalCard($runtime->pathGuard, null !== $runtime->trash, $color, $runtime->tasks, $runtime->forge);
        $this->gate = new ApprovalGate($runtime->permissions, $runtime->registry);
    }

    public function handle(PendingApproval $approval): void
    {
        $decision = $this->gate->decide($approval);
        $approval = $decision->approval;

        switch ($decision->outcome) {
            case GateOutcome::Forbidden:
                $this->transcript->addSystem('_✗ refused locally: this command is blocked by policy_');
                $this->send($approval, false);

                return;
            case GateOutcome::Covered:
                $this->transcript->addSystem('_✓ auto-approved: '.TerminalText::sanitize((string) $decision->rule?->describe()).'_');
                $this->send($approval, true);

                return;
            case GateOutcome::Ask:
                $this->prompts->enqueue(new ApprovalPrompt($approval, $this->card, $this->onDecision(...), $decision->suggestedPrefix));
        }
    }

    public function showPermissions(): void
    {
        $rules = $this->runtime->permissions->all();
        if ([] === $rules) {
            $this->transcript->addSystem('_No remembered permission in this project._');

            return;
        }

        $items = [];
        foreach ($rules as $index => $rule) {
            $items[] = ['value' => (string) $index, 'label' => TerminalText::sanitize($rule->describe()), 'description' => $rule->persistent ? 'this project' : 'this session'];
        }

        $this->completion->close();
        $this->prompts->open(new PickerPrompt('Remembered permissions — pick one to revoke:', $items, function (string $index): void {
            $this->runtime->permissions->revoke((int) $index);
            $this->transcript->addSystem('_Permission revoked._');
        }));
    }

    private function onDecision(PendingApproval $approval, ApprovalChoice $choice): void
    {
        if ($choice->isApproved() && ApprovalChoice::Once !== $choice) {
            $this->remember($approval, $choice);
        }

        $this->transcript->addSystem(match ($choice) {
            ApprovalChoice::Once => '_✓ approved_',
            ApprovalChoice::Session => '_✓ approved for this session_',
            ApprovalChoice::Always => '_✓ approved, remembered for this project_',
            ApprovalChoice::Deny => '_✗ denied_',
        });
        ($this->renderStatus)();

        $this->send($approval, $choice->isApproved());
    }

    private function remember(PendingApproval $approval, ApprovalChoice $choice): void
    {
        $permissions = $this->runtime->permissions;
        if (PermissionRule::isFileEdit($approval->toolName)) {
            $rule = new PermissionRule(PermissionRule::FS_WRITE, [], false, persistent: false);
        } elseif (PermissionRule::FS_MOVE === $approval->toolName) {
            $rule = true === ($approval->arguments['overwrite'] ?? false) ? null : new PermissionRule(PermissionRule::FS_MOVE, [], false, persistent: false);
        } elseif (PermissionRule::isServerTool($approval->toolName)) {
            $rule = new PermissionRule($approval->toolName, [], false, persistent: false);
        } else {
            $prefix = $permissions->suggestPrefix((string) ($approval->arguments['command'] ?? ''));
            $rule = null === $prefix ? null : new PermissionRule(PermissionRule::SHELL_RUN, $prefix, true === ($approval->arguments['network'] ?? false), persistent: ApprovalChoice::Always === $choice);
        }

        if (null === $rule) {
            return;
        }

        try {
            $permissions->add($rule);
        } catch (\Throwable $e) {
            $this->transcript->addError('✗ Could not save the permission: '.TerminalText::sanitize($e->getMessage()));
        }
    }

    private function send(PendingApproval $approval, bool $approved): void
    {
        $session = ($this->session)();
        if (null === $session) {
            return;
        }

        try {
            // the server's own "remember" would cover the whole tool: the local rules are the only memory
            $session->decideApproval($approval->id, $approval->toolName, $approval->arguments, $approved, false);
        } catch (SessionRevokedException $e) {
            ($this->onRevoked)($e);
        } catch (\Throwable $e) {
            $this->transcript->addError('✗ Error sending your decision: '.TerminalText::sanitize($e->getMessage()));
        }
    }
}

<?php

declare(strict_types=1);

namespace Ada\Cli\Tests\Policy;

use Ada\Cli\Config\SettingKey;
use Ada\Cli\Config\Settings;
use Ada\Cli\Policy\ApprovalLedger;
use Ada\Cli\Policy\CommandPolicy;
use Ada\Cli\Policy\LocalPolicy;
use Ada\Cli\Policy\PlanMode;
use PHPUnit\Framework\TestCase;

final class LocalPolicyTest extends TestCase
{
    public function testAReadOnlyToolAlwaysProceeds(): void
    {
        $policy = new LocalPolicy(new ApprovalLedger(), new CommandPolicy());

        self::assertNull($policy->authorize('conv-1', 'fs_read', readOnly: true, arguments: ['path' => 'x']));
    }

    public function testAWriteToolWithNoApprovalIsRefused(): void
    {
        $policy = new LocalPolicy(new ApprovalLedger(), new CommandPolicy());

        self::assertNotNull($policy->authorize('conv-1', 'fs_write', readOnly: false, arguments: ['path' => 'x']));
    }

    public function testAWriteToolWithDifferentApprovedArgumentsIsRefused(): void
    {
        $ledger = new ApprovalLedger();
        $ledger->record('conv-1', 'fs_write', ['path' => 'a.txt', 'content' => 'safe'], remember: false);

        $policy = new LocalPolicy($ledger, new CommandPolicy());

        self::assertNotNull($policy->authorize('conv-1', 'fs_write', readOnly: false, arguments: ['path' => 'a.txt', 'content' => 'different']));
    }

    public function testAWriteToolWithAMatchingApprovalProceeds(): void
    {
        $ledger = new ApprovalLedger();
        $ledger->record('conv-1', 'fs_write', ['path' => 'a.txt'], remember: false);

        $policy = new LocalPolicy($ledger, new CommandPolicy());

        self::assertNull($policy->authorize('conv-1', 'fs_write', readOnly: false, arguments: ['path' => 'a.txt']));
    }

    public function testAnApprovedShellCommandStillHitsTheCommandBlacklist(): void
    {
        $ledger = new ApprovalLedger();
        $ledger->record('conv-1', 'shell_run', ['command' => 'sudo reboot'], remember: false);

        $policy = new LocalPolicy($ledger, new CommandPolicy());

        self::assertNotNull($policy->authorize('conv-1', 'shell_run', readOnly: false, arguments: ['command' => 'sudo reboot']));
    }

    public function testAReadOnlyToolIsBlockedOnAPublicTierByDefault(): void
    {
        $policy = new LocalPolicy(new ApprovalLedger(), new CommandPolicy());

        $refusal = $policy->authorize('conv-1', 'fs_read', readOnly: true, arguments: ['path' => 'x'], tierIsPublic: true);

        self::assertNotNull($refusal);
    }

    public function testAPrivateTierIsNeverBlockedByThePublicTierGuard(): void
    {
        $policy = new LocalPolicy(new ApprovalLedger(), new CommandPolicy());

        self::assertNull($policy->authorize('conv-1', 'fs_read', readOnly: true, arguments: ['path' => 'x'], tierIsPublic: false));
    }

    public function testThePublicTierGuardCanBeTurnedOff(): void
    {
        $settings = Settings::defaults();
        $settings->set(SettingKey::BlockToolsOnPublicTier, 'off');

        $policy = new LocalPolicy(new ApprovalLedger(), new CommandPolicy(), $settings);

        self::assertNull($policy->authorize('conv-1', 'fs_read', readOnly: true, arguments: ['path' => 'x'], tierIsPublic: true));
    }

    public function testAReadOnlySessionRefusesAnyWritingToolEvenWithAnApproval(): void
    {
        $ledger = new ApprovalLedger();
        $ledger->record('conv-1', 'fs_write', ['path' => 'a.txt'], remember: false);
        $policy = new LocalPolicy($ledger, new CommandPolicy(), readOnlyMode: true);

        $refusal = $policy->authorize('conv-1', 'fs_write', readOnly: false, arguments: ['path' => 'a.txt']);

        self::assertNotNull($refusal);
        self::assertStringContainsString('read-only', $refusal->message);
        self::assertNull($policy->authorize('conv-1', 'fs_read', readOnly: true, arguments: ['path' => 'a.txt']));
    }

    public function testPlanModeRefusesAWriteEvenWithAnApprovalAndLeavesTheApprovalUnspent(): void
    {
        $ledger = new ApprovalLedger();
        $ledger->record('conv-1', 'fs_write', ['path' => 'a.txt'], remember: false);
        $mode = new PlanMode();
        $policy = new LocalPolicy($ledger, new CommandPolicy(), planMode: $mode);
        $mode->enter();

        $refusal = $policy->authorize('conv-1', 'fs_write', readOnly: false, arguments: ['path' => 'a.txt']);

        self::assertNotNull($refusal);
        self::assertStringContainsString('plan mode: propose a plan first', $refusal->message);

        $mode->leave();
        self::assertNull($policy->authorize('conv-1', 'fs_write', readOnly: false, arguments: ['path' => 'a.txt']), 'leaving the mode restores the approval that was never spent');
    }

    public function testPlanModeStillLetsReadOnlyToolsRun(): void
    {
        $mode = new PlanMode();
        $mode->enter();
        $policy = new LocalPolicy(new ApprovalLedger(), new CommandPolicy(), planMode: $mode);

        self::assertNull($policy->authorize('conv-1', 'fs_read', readOnly: true, arguments: ['path' => 'a.txt']));
        self::assertNull($policy->authorize('conv-1', 'shell_read', readOnly: true, arguments: ['command' => 'git status']));
        self::assertNull($policy->authorize('conv-1', 'plan_propose', readOnly: true, arguments: ['plan' => '# Plan']));
    }

    public function testPlanModeRefusesShellRun(): void
    {
        $mode = new PlanMode();
        $mode->enter();
        $policy = new LocalPolicy(new ApprovalLedger(), new CommandPolicy(), planMode: $mode);

        self::assertNotNull($policy->authorize('conv-1', 'shell_run', readOnly: false, arguments: ['command' => 'ls']));
    }
}

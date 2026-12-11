<?php

declare(strict_types=1);

namespace Ada\Cli\Tests\Tui;

use Ada\Cli\Tests\Tool\WorkspaceFixtureTrait;
use PHPUnit\Framework\TestCase;

/**
 * Plan mode through the whole screen: the toggle, the note the model reads, the decision prompt that
 * waits for the turn to end, and who owns the focus.
 */
final class ChatScreenPlanTest extends TestCase
{
    use WorkspaceFixtureTrait;

    private const array APPROVAL = ['type' => 'approval_request', 'id' => 5, 'tool_name' => 'fs_write', 'tool_label' => 'Write file', 'arguments_summary' => 'a.txt', 'arguments' => ['path' => 'a.txt', 'content' => 'x']];

    public function testTheSlashCommandTurnsPlanModeOnAndOffAndTheStatusBarSaysSo(): void
    {
        $h = $this->connected();

        $h->submit('/plan');
        self::assertStringContainsString('Plan mode on', $h->screen());
        self::assertTrue($h->runtime->planMode->isActive());
        self::assertStringContainsString('plan · ', $h->screen());

        $h->submit('/plan');
        self::assertStringContainsString('Plan mode off', $h->screen());
        self::assertFalse($h->runtime->planMode->isActive());
    }

    public function testShiftTabTogglesPlanMode(): void
    {
        $h = $this->connected();

        $h->type("\x1b[Z");
        self::assertTrue($h->runtime->planMode->isActive());

        $h->type("\x1b[Z");
        self::assertFalse($h->runtime->planMode->isActive());
    }

    public function testShiftTabDoesNothingInFrontOfAPrompt(): void
    {
        $h = $this->connected();
        $h->submit('go');
        $h->emit(self::APPROVAL);

        $h->type("\x1b[Z");

        self::assertFalse($h->runtime->planMode->isActive());
    }

    public function testTheModelIsToldAboutPlanModeInTheMessageButTheTranscriptShowsWhatWasTyped(): void
    {
        $h = $this->connected();
        $h->submit('/plan');

        $h->submit('add a feature');

        $sent = $this->sentMessages($h);
        self::assertCount(1, $sent);
        self::assertStringStartsWith('Plan mode is on:', $sent[0]);
        self::assertStringEndsWith('add a feature', $sent[0]);
        self::assertStringNotContainsString('explore with read-only tools only', $h->screen());
    }

    public function testThePlanPromptOpensWhenTheTurnIsOverEvenAfterAHumanDelay(): void
    {
        $h = $this->connected();
        $h->submit('go');
        $h->session->emitPlan('# Plan');
        $h->tick(3, advanceSeconds: 120.0);

        self::assertStringNotContainsString('Proposed plan', $h->screen(), 'held while the turn runs');

        $h->emit(['type' => 'turn_complete']);

        self::assertStringContainsString('Proposed plan', $h->screen());
        self::assertStringContainsString('Approve', $h->screen());
        self::assertStringContainsString('Keep planning', $h->screen());
    }

    public function testApprovingLeavesPlanModeAndSendsTheDecision(): void
    {
        $h = $this->connected();
        $h->submit('/plan');
        $h->submit('go');
        $this->proposeAfterTurn($h, '# Plan');

        $h->enter();

        self::assertFalse($h->runtime->planMode->isActive());
        self::assertSame([['Plan approved: plan mode is off, carry the plan out.', null]], $h->session->calls('sendMessage'));
        self::assertNull($h->session->pendingPlan());
        self::assertStringNotContainsString('plan · ', $h->screen());
    }

    public function testKeepPlanningStaysInPlanModeAndSendsNothing(): void
    {
        $h = $this->connected();
        $h->submit('/plan');
        $h->submit('go');
        $this->proposeAfterTurn($h, '# Plan');

        $h->down()->enter();

        self::assertTrue($h->runtime->planMode->isActive());
        self::assertSame([], $h->session->calls('sendMessage'));
        self::assertStringContainsString('Still in plan mode', $h->screen());
    }

    public function testEscapeMeansKeepPlanning(): void
    {
        $h = $this->connected();
        $h->submit('/plan');
        $h->submit('go');
        $this->proposeAfterTurn($h, '# Plan');

        $h->esc();

        self::assertTrue($h->runtime->planMode->isActive());
        self::assertSame([], $h->session->calls('sendMessage'));
        self::assertNull($h->session->pendingPlan());
    }

    public function testCancellingDropsThePlanAndLeavesPlanModeWithoutSendingAnything(): void
    {
        $h = $this->connected();
        $h->submit('/plan');
        $h->submit('go');
        $this->proposeAfterTurn($h, '# Plan');

        $h->down()->down()->enter();

        self::assertFalse($h->runtime->planMode->isActive());
        self::assertSame([], $h->session->calls('sendMessage'));
        self::assertStringContainsString('Plan dropped', $h->screen());
    }

    public function testThePlanWaitsForAnApprovalAlreadyOnScreen(): void
    {
        $h = $this->connected();
        $h->submit('go');
        $h->emit(self::APPROVAL);
        $this->proposeAfterTurn($h, '# Plan');

        self::assertStringContainsString('Run this tool call once', $h->screen());
        self::assertStringNotContainsString('Keep planning', $h->screen());

        $h->enter();

        self::assertStringContainsString('Keep planning', $h->screen());
        self::assertStringNotContainsString('Run this tool call once', $h->screen());
    }

    public function testANewConversationLeavesPlanMode(): void
    {
        $h = $this->connected();
        $h->submit('/plan');

        $h->submit('/new');

        self::assertFalse($h->runtime->planMode->isActive());
    }

    private function proposeAfterTurn(TuiHarness $h, string $plan): void
    {
        $h->session->emitPlan($plan);
        $h->tick();
        $h->emit(['type' => 'turn_complete']);
    }

    /**
     * @return list<string>
     */
    private function sentMessages(TuiHarness $h): array
    {
        return array_map(static fn (array $call): string => (string) $call[0], [...$h->session->calls('startConversation'), ...$h->session->calls('sendMessage')]);
    }

    private function connected(): TuiHarness
    {
        $this->createWorkspace();

        return TuiHarness::boot($this->root)->connect();
    }
}

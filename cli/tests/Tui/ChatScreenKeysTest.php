<?php

declare(strict_types=1);

namespace Ada\Cli\Tests\Tui;

use Ada\Cli\Api\Dto\Tier;
use Ada\Cli\Tests\Tool\WorkspaceFixtureTrait;
use PHPUnit\Framework\TestCase;

/**
 * Keys that must mean the same thing whichever widget holds the focus.
 */
final class ChatScreenKeysTest extends TestCase
{
    use WorkspaceFixtureTrait;

    public function testCtrlCStopsTheTurnFromTheFocusedApprovalPrompt(): void
    {
        $h = $this->connected();
        $h->submit('write it');
        $h->emit(['type' => 'approval_request', 'id' => 3, 'tool_name' => 'fs_write', 'tool_label' => 'Write file', 'arguments_summary' => 'a.txt', 'arguments' => ['path' => 'a.txt', 'content' => 'x']]);
        self::assertStringContainsString('Approve', $h->screen());

        $h->ctrlC();

        self::assertCount(1, $h->session->calls('stopStreaming'));
        self::assertStringNotContainsString('Run this tool call once', $h->screen());
        $h->type('x');
        self::assertStringContainsString('│ x', $h->screen());
    }

    public function testTheFirstCtrlCOnAnEmptyInputIsDrawnWithoutAForcedRender(): void
    {
        $h = $this->connected();
        $h->drain();

        $h->ctrlC()->tick();

        self::assertStringContainsString('Press ctrl+c again to exit', $h->drain());
    }

    public function testEscapeClearingTheInputIsDrawnWithoutAForcedRender(): void
    {
        $h = $this->connected();
        $h->type('draft');
        $h->drain();

        $h->esc()->esc()->tick();

        self::assertStringNotContainsString('draft', $h->drain());
    }

    public function testAStopNeverArmsTheExit(): void
    {
        $h = $this->connected();
        $h->submit('long task');

        $h->ctrlC();
        self::assertCount(1, $h->session->calls('stopStreaming'));

        $h->ctrlC();
        self::assertTrue($h->tui->isRunning());
        self::assertStringContainsString('Press ctrl+c again to exit', $h->screen());
    }

    public function testTheFirstEscapeWithTextOnlyWarnsAndKeepsTheDraft(): void
    {
        $h = $this->connected();
        $h->type('draft');

        $h->esc();

        self::assertStringContainsString('Press esc again to clear', $h->screen());
        self::assertStringContainsString('│ draft', $h->screen());
    }

    public function testASecondEscapeAfterTheWindowExpiredOnlyWarnsAgain(): void
    {
        $h = $this->connected();
        $h->type('draft');

        $h->esc();
        $h->tick(1, 0.9);
        $h->esc();

        self::assertStringContainsString('│ draft', $h->screen());
        self::assertStringContainsString('Press esc again to clear', $h->screen());
    }

    public function testADraftClearedByEscapeComesBackWithUp(): void
    {
        $h = $this->connected();
        $h->type('draft')->esc()->esc();
        self::assertStringNotContainsString('│ draft', $h->screen());

        $h->up();

        self::assertStringContainsString('│ draft', $h->screen());
    }

    public function testADraftClearedByCtrlCComesBackWithUp(): void
    {
        $h = $this->connected();
        $h->type('draft')->ctrlC();
        self::assertStringNotContainsString('│ draft', $h->screen());

        $h->up();

        self::assertStringContainsString('│ draft', $h->screen());
    }

    public function testASecondCtrlCWithinTheWindowQuitsButNotAfterIt(): void
    {
        $h = $this->connected();
        $h->ctrlC();
        $h->tick(1, 0.5);
        $h->ctrlC();
        self::assertFalse($h->tui->isRunning());

        $h = $this->connected();
        $h->ctrlC();
        $h->tick(1, 0.9);
        $h->ctrlC();
        self::assertTrue($h->tui->isRunning());
    }

    public function testCtrlDOnAnEmptyInputWarnsThenQuitsOnTheSecondPress(): void
    {
        $h = $this->connected();
        $h->drain();

        $h->ctrlD()->tick();
        self::assertTrue($h->tui->isRunning());
        self::assertStringContainsString('Press ctrl+d again to exit', $h->drain());

        $h->ctrlD();
        self::assertFalse($h->tui->isRunning());
    }

    public function testCtrlDWithTextStillDeletesTheCharacterUnderTheCursor(): void
    {
        $h = $this->connected();
        $h->type('abc')->left()->left();

        $h->ctrlD();

        self::assertStringContainsString('│ ac', $h->screen());
        self::assertStringNotContainsString('Press ctrl+d again', $h->screen());
        self::assertTrue($h->tui->isRunning());
    }

    public function testCtrlCThenCtrlDDoesNotQuit(): void
    {
        $h = $this->connected();

        $h->ctrlC()->ctrlD();

        self::assertTrue($h->tui->isRunning());
        self::assertStringContainsString('Press ctrl+d again to exit', $h->screen());
    }

    public function testCtrlDDuringATurnDoesNotQuit(): void
    {
        $h = $this->connected();
        $h->submit('long task');

        $h->ctrlD()->ctrlD();

        self::assertTrue($h->tui->isRunning());
        self::assertSame([], $h->session->calls('stopStreaming'));
    }

    public function testCtrlDAfterTheWindowExpiredOnlyWarnsAgain(): void
    {
        $h = $this->connected();

        $h->ctrlD();
        $h->tick(1, 0.9);
        $h->ctrlD();

        self::assertTrue($h->tui->isRunning());
    }

    public function testCtrlCClosesTheSettingsPanel(): void
    {
        $h = $this->connected();
        $h->submit('/config');
        self::assertStringContainsString('Desktop notifications', $h->screen());

        $h->ctrlC();

        self::assertStringNotContainsString('Desktop notifications', $h->screen());
        self::assertTrue($h->tui->isRunning());
    }

    public function testF6DoesNotMoveTheFocusToAHiddenWidget(): void
    {
        $h = $this->connected();

        $h->type("\x1b[17~");
        $h->type('x');

        self::assertStringContainsString('│ x', $h->screen());
    }

    public function testAnArrowKeyIsNotTakenForEscape(): void
    {
        $h = $this->connected();
        $h->type('draft');

        $h->up();

        self::assertStringContainsString('draft', $h->screen());
    }

    public function testEscapeIgnoresAnApprovalThatNeedsAnExplicitChoice(): void
    {
        $h = $this->connected();
        $h->submit('write it');
        $h->emit(['type' => 'approval_request', 'id' => 3, 'tool_name' => 'fs_write', 'tool_label' => 'Write file', 'arguments_summary' => 'a.txt', 'arguments' => ['path' => 'a.txt', 'content' => 'x']]);

        $h->esc();
        self::assertStringContainsString('Run this tool call once', $h->screen());
        self::assertSame([], $h->session->calls('decideApproval'));
    }

    public function testEscapeClosesTheTierPicker(): void
    {
        $h = $this->connected();
        $h->session->tiers = [new Tier('fast', 'Fast', 'Quick answers', true, 'private', [])];
        $h->submit('/model');
        self::assertStringContainsString('Fast (private)', $h->screen());

        $h->esc();

        self::assertStringNotContainsString('Fast (private)', $h->screen());
        $h->type('x');
        self::assertStringContainsString('│ x', $h->screen());
    }

    public function testEscapeClearsTheInput(): void
    {
        $h = $this->connected();
        $h->type('draft');

        $h->esc()->esc();

        self::assertStringNotContainsString('draft', $h->screen());
    }

    private function connected(): TuiHarness
    {
        $this->createWorkspace();

        return TuiHarness::boot($this->root)->connect();
    }
}

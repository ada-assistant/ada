<?php

declare(strict_types=1);

namespace Ada\Cli\Tests\Tui;

use Ada\Cli\Tests\Tool\WorkspaceFixtureTrait;
use PHPUnit\Framework\TestCase;

/**
 * The disconnected screen — the state reachable without a session. The connected states are in
 * ChatScreenConnectedTest. A device flow itself (InteractiveLogin::start() posts to the server) is
 * out of reach; that path stays covered by the manual verification in the plan.
 */
final class ChatScreenTest extends TestCase
{
    use WorkspaceFixtureTrait;

    private TuiHarness $harness;

    public function testShowsTheLoginNoticeWhenNoSessionIsConnected(): void
    {
        $h = $this->harness();
        $output = $h->screen();

        self::assertStringContainsString('Not connected', $output);
        self::assertStringContainsString('/login', $output);
    }

    public function testShowsTheLoginNoticeWhenNoServerIsKnownEither(): void
    {
        $h = $this->harness();
        $h->screen->declareDisconnected(null);
        $output = $h->screen();

        self::assertStringContainsString('Not connected', $output);
        self::assertStringContainsString('/login', $output);
    }

    public function testNeverStartsADeviceFlowOnItsOwn(): void
    {
        $h = $this->harness();
        $output = $h->screen();
        self::assertStringNotContainsString('Connect this device', $output);
        self::assertStringNotContainsString('Server URL', $output);

        $h->submit('/logout');
        $output = $h->screen();
        self::assertStringNotContainsString('Connect this device', $output);
        self::assertStringNotContainsString('Server URL', $output);
        self::assertStringContainsString('Not connected', $output);
    }

    public function testRefusesToSendAMessageWithoutASessionAndKeepsTheInputValue(): void
    {
        $h = $this->harness();

        $h->submit('hello there');

        $output = $h->screen();
        self::assertStringContainsString('Message not sent', $output);
        self::assertStringContainsString('Not connected · Type /login', $output);
        self::assertStringContainsString('hello there', $output);
    }

    public function testLoginClearsThePreviousTranscript(): void
    {
        $h = $this->harness();
        $h->screen->declareDisconnected(null);

        $h->submit('/help');
        self::assertStringContainsString('/model', $h->screen());

        $h->submit('/login');
        $output = $h->screen();

        self::assertStringNotContainsString('/model', $output);
        self::assertStringContainsString('No server configured', $output);
    }

    public function testStillRunsSlashCommandsWithoutASession(): void
    {
        $h = $this->harness();

        $h->submit('/help');
        $output = $h->screen();
        self::assertStringContainsString('/login', $output);
        self::assertStringContainsString('/model', $output);

        $h->submit('/clear');
        $output = $h->screen();
        self::assertStringNotContainsString('/help', $output);
        self::assertStringContainsString('Not connected · Type /login', $output);
    }

    public function testRefusesTheTierPickerWithoutASession(): void
    {
        $h = $this->harness();

        $h->submit('/model');

        self::assertStringContainsString('Cannot pick a tier', $h->screen());
    }

    public function testStatusLineReportsAKnownServerAsNotConnected(): void
    {
        $h = $this->harness();

        self::assertStringContainsString('ada.example.test · not connected', $h->screen());
    }

    public function testShowsARoundedFrameAroundTheInput(): void
    {
        $h = $this->harness();

        $output = $h->screen();

        self::assertStringContainsString('╭', $output);
        self::assertStringContainsString('╰', $output);
    }

    public function testShowsThePlaceholderWhenEmptyAndHidesItAfterTyping(): void
    {
        $h = $this->harness();

        $before = $h->screen();
        self::assertStringContainsString('Type a message and press Enter', $before);

        $h->type('h');
        $after = $h->screen();
        self::assertStringNotContainsString('Type a message and press Enter', $after);
    }

    public function testConfigOpensAFullScreenPanel(): void
    {
        $h = $this->harness();

        $h->submit('/config');
        $output = $h->screen();

        self::assertStringContainsString('Desktop notifications', $output);
        // the whole chat view — transcript and input alike — is hidden, not just overlaid
        self::assertStringNotContainsString('Type a message and press Enter', $output);
    }

    public function testSpaceCyclesASettingAndPersistsIt(): void
    {
        $h = $this->harness();

        $h->submit('/config');
        $h->down();
        $before = $h->screen();
        // the description sits inline, right after the label, only for the selected row
        self::assertStringContainsString('Desktop notifications Notify on a prompt', $before);
        self::assertStringContainsString('turn. all', $before);

        $h->type(' ');
        self::assertStringContainsString('turn. prompts', $h->screen());

        $stored = json_decode((string) file_get_contents($this->root.'/config.json'), true);
        self::assertSame('prompts', $stored['notifications']);
    }

    public function testTheDefaultTierCannotBeChangedWhileDisconnected(): void
    {
        $h = $this->harness();

        $h->submit('/config');
        $h->type(' ');
        $output = $h->screen();

        self::assertStringContainsString('Default tier', $output);
        self::assertStringContainsString('(server default)', $output);
        self::assertStringContainsString('tiers could not be loaded', $output);
        self::assertArrayNotHasKey('default_tier', json_decode((string) @file_get_contents($this->root.'/config.json'), true) ?? []);
    }

    public function testEscapeClosesThePanelAndRestoresTheChat(): void
    {
        $h = $this->harness();

        $h->submit('/config');
        $h->esc();
        $output = $h->screen();

        self::assertStringNotContainsString('Desktop notifications', $output);
        self::assertStringContainsString('Type a message and press Enter', $output);
    }

    public function testShiftEnterInsertsANewLineWithoutSubmitting(): void
    {
        $h = $this->harness();

        $h->type('hello');
        // xterm modifyOtherKeys encoding of shift+enter — the terminal isn't Kitty-capable here
        $h->shiftEnter();
        $h->type('world');

        $output = $h->screen();

        // each logical line renders as its own framed row, not "hello world" on one line
        self::assertStringContainsString('hello │', $output);
        self::assertStringContainsString('│ world', $output);
        // no turn started, and the draft is still in the box, not yet sent
        self::assertStringNotContainsString('Message not sent', $output);
    }

    public function testCtrlCWithTextOnlyClearsTheInputWithoutArmingTheExit(): void
    {
        $h = $this->harness();

        $h->type('hello');
        $h->ctrlC();

        $output = $h->screen();
        self::assertStringNotContainsString('hello', $output);
        self::assertStringNotContainsString('Press ctrl+c again to exit', $output);
        self::assertTrue($h->tui->isRunning());

        // the press that only cleared the input never counts towards the exit confirmation —
        // this next one (now on an empty input) is the "first" one again
        $h->ctrlC();
        self::assertTrue($h->tui->isRunning());
        self::assertStringContainsString('Press ctrl+c again to exit', $h->screen());
    }

    public function testCtrlCOnAnEmptyInputArmsAWarningThenQuitsOnTheSecondPress(): void
    {
        $h = $this->harness();

        $h->ctrlC();

        self::assertTrue($h->tui->isRunning());
        self::assertStringContainsString('Press ctrl+c again to exit', $h->screen());

        $h->ctrlC();

        self::assertFalse($h->tui->isRunning());
    }

    public function testTypingDisarmsTheExitWarning(): void
    {
        $h = $this->harness();

        $h->ctrlC();
        self::assertStringContainsString('Press ctrl+c again to exit', $h->screen());

        $h->type('h');
        $output = $h->screen();
        self::assertStringNotContainsString('Press ctrl+c again to exit', $output);

        // disarmed: this Ctrl+C only clears the freshly typed character, it does not quit
        $h->ctrlC();
        self::assertTrue($h->tui->isRunning());
    }

    private function harness(): TuiHarness
    {
        $this->createWorkspace();
        $this->harness = TuiHarness::boot($this->root);
        $this->harness->screen->declareDisconnected('https://ada.example.test');

        return $this->harness;
    }
}

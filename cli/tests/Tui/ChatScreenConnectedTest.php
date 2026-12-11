<?php

declare(strict_types=1);

namespace Ada\Cli\Tests\Tui;

use Ada\Cli\Api\Dto\ReasoningMode;
use Ada\Cli\Api\Dto\Tier;
use Ada\Cli\Auth\Credentials;
use Ada\Cli\Http\SessionRevokedException;
use Ada\Cli\Tests\Tool\WorkspaceFixtureTrait;
use PHPUnit\Framework\TestCase;

/**
 * The connected screen: events pushed by a fake session, keys typed with a human's reaction time
 * (the clock only moves through tick()), the whole screen read back.
 */
final class ChatScreenConnectedTest extends TestCase
{
    use WorkspaceFixtureTrait;

    public function testStreamsTheAssistantAnswerIntoASingleBlock(): void
    {
        $h = $this->connected();

        $h->submit('hi');
        self::assertSame([['hi', null]], $h->session->calls('startConversation'));

        $h->emit(['type' => 'assistant_start', 'stream_id' => 's1', 'content' => '']);
        $h->emit(['type' => 'assistant_update', 'stream_id' => 's1', 'content' => 'Hel']);
        self::assertStringContainsString('Hel', $h->screen());
        self::assertStringNotContainsString('Hello', $h->screen());

        $h->emit(['type' => 'assistant_update', 'stream_id' => 's1', 'content' => 'Hello']);
        self::assertStringContainsString('Hello', $h->screen());

        $h->emit(['type' => 'assistant_final', 'stream_id' => 's1', 'content' => 'Hello']);
        $h->emit(['type' => 'turn_complete']);

        self::assertSame(1, substr_count($h->screen(), 'Hello'));
    }

    public function testAnApprovalCanBeAnsweredAfterAHumanDelayAndAnEarlyTurnComplete(): void
    {
        $h = $this->connected();
        $h->submit('write it');
        $arguments = ['path' => 'notes.txt', 'content' => 'hello'];

        $h->emit(['type' => 'approval_request', 'id' => 7, 'tool_name' => 'fs_write', 'tool_label' => 'Write file', 'arguments_summary' => 'notes.txt', 'arguments' => $arguments]);
        self::assertStringContainsString('Approve', $h->screen());

        // the turn can end server-side while the human is still reading the card
        $h->emit(['type' => 'turn_complete']);
        $h->tick(times: 3, advanceSeconds: 0.5);

        // "Approve all file edits" is the second choice; the server is never told to remember it
        $h->down()->enter();

        self::assertSame([[7, 'fs_write', $arguments, true, false, false]], $h->session->calls('decideApproval'));
        self::assertStringContainsString('✓ approved', $h->screen());

        // focus is back on the input: typed text lands there
        $h->type('x');
        self::assertStringContainsString('│ x', $h->screen());
    }

    public function testApprovingAllFileEditsCoversTheNextFsEdit(): void
    {
        $this->createWorkspace();
        file_put_contents($this->root.'/notes.txt', "one\ntwo\n");
        $h = TuiHarness::boot($this->root, withTools: true, readOnly: false)->connect();
        $h->submit('edit it');
        $arguments = ['path' => 'notes.txt', 'old_string' => 'two', 'new_string' => '2'];

        $h->emit(['type' => 'approval_request', 'id' => 7, 'tool_name' => 'fs_edit', 'tool_label' => 'Edit file', 'arguments_summary' => 'notes.txt', 'arguments' => $arguments]);
        self::assertStringContainsString('-two', $h->screen());
        self::assertStringContainsString('Approve all file edits', $h->screen());
        $h->down()->enter();

        $h->emit(['type' => 'approval_request', 'id' => 8, 'tool_name' => 'fs_edit', 'tool_label' => 'Edit file', 'arguments_summary' => 'notes.txt', 'arguments' => $arguments]);

        self::assertSame([[7, 'fs_edit', $arguments, true, false, false], [8, 'fs_edit', $arguments, true, false, false]], $h->session->calls('decideApproval'));
    }

    public function testAServerQualifiedDeviceToolNameIsRecordedAndShownUnderItsLocalName(): void
    {
        $this->createWorkspace();
        $h = TuiHarness::boot($this->root, withTools: true, readOnly: false)->connect();
        $h->submit('write it');
        $arguments = ['path' => 'notes.txt', 'content' => 'hello'];

        $h->emit(['type' => 'approval_request', 'id' => 7, 'tool_name' => 'device_laptop_fs_write', 'tool_label' => 'Write file', 'arguments_summary' => 'notes.txt', 'arguments' => $arguments]);
        self::assertStringContainsString('+hello', $h->screen());

        $h->enter();

        self::assertSame([[7, 'fs_write', $arguments, true, false, false]], $h->session->calls('decideApproval'));
    }

    public function testCtrlCStopsTheStreamKeepsThePartialAnswerAndThenArmsTheExit(): void
    {
        $h = $this->connected();
        $h->submit('hi');
        $h->emit(['type' => 'assistant_start', 'stream_id' => 's1', 'content' => '']);
        $h->emit(['type' => 'assistant_update', 'stream_id' => 's1', 'content' => 'partial answer']);

        $h->ctrlC();

        self::assertCount(1, $h->session->calls('stopStreaming'));
        self::assertStringContainsString('partial answer', $h->screen());
        self::assertTrue($h->tui->isRunning());

        $h->ctrlC();
        self::assertTrue($h->tui->isRunning());
        self::assertStringContainsString('Press ctrl+c again to exit', $h->screen());

        $h->ctrlC();
        self::assertFalse($h->tui->isRunning());
    }

    public function testTheModelPickerSetsTheTierOfTheNextMessage(): void
    {
        $h = $this->connected();
        $h->session->tiers = [
            new Tier('fast', 'Fast', 'Quick answers', true, 'private', []),
            new Tier('expert', 'Expert', 'Deepest reasoning', false, 'private', []),
        ];

        $h->submit('/model');
        self::assertStringContainsString('Expert (private)', $h->screen());

        $h->down()->enter();
        $h->submit('hello');

        self::assertSame([['hello', 'expert']], $h->session->calls('startConversation'));
        self::assertStringContainsString('tier expert', $h->screen());
    }

    public function testAnErrorEventIsShownAndEndsTheTurn(): void
    {
        $h = $this->connected();
        $h->submit('hi');

        $h->emit(['type' => 'error', 'message' => 'the model is unreachable']);

        self::assertStringContainsString('the model is unreachable', $h->screen());

        // the turn is over: the next message goes out instead of being swallowed
        $h->submit('again');
        self::assertSame([['again', null]], $h->session->calls('sendMessage'));
    }

    public function testARevokedSessionDisconnectsAndClearsTheStoredCredentials(): void
    {
        $h = $this->connected();
        $h->credentialStore->save(new Credentials('https://ada.example.test', 'device-public-id', 'test-device', 'ada_test-token'));
        $h->submit('first');
        $h->emit(['type' => 'turn_complete']);

        $h->session->throwOn('sendMessage', new SessionRevokedException('Session revoked or expired.'));
        $h->submit('second');

        self::assertStringContainsString('Not connected', $h->screen());
        self::assertNull($h->credentialStore->load());
    }

    public function testARevokedSessionKeepsCredentialsAnotherTerminalStoredSince(): void
    {
        $h = $this->connected();
        $h->credentialStore->save(new Credentials('https://ada.example.test', 'device-public-id', 'test-device', 'ada_fresh-login-elsewhere'));
        $h->submit('first');
        $h->emit(['type' => 'turn_complete']);

        $h->session->throwOn('sendMessage', new SessionRevokedException('Session revoked or expired.'));
        $h->submit('second');

        self::assertStringContainsString('Not connected', $h->screen());
        self::assertSame('ada_fresh-login-elsewhere', $h->credentialStore->load()?->token);
    }

    public function testAPumpErrorIsShownInTheStatusBarWithoutThrowing(): void
    {
        $h = $this->connected();

        $h->session->failNextPumpWith(new \RuntimeException('boom'));
        $h->tick();

        self::assertStringContainsString('connection error: boom', $h->screen());
    }

    public function testResizingKeepsTheFrameAndTheStatusBar(): void
    {
        $h = $this->connected();

        $h->terminal->simulateResize(60, 20);
        $h->tick();
        $screen = $h->screen();

        self::assertStringContainsString('╭', $screen);
        self::assertStringContainsString('╰', $screen);
        self::assertStringContainsString('ada.example.test', $screen);
    }

    public function testAModelWithReasoningModesAsksForTheModeAndSendsIt(): void
    {
        $h = $this->connected();
        $h->session->tiers = [
            new Tier('fast', 'Fast', 'Quick answers', true, 'private', []),
            new Tier('expert', 'Expert', 'Deepest reasoning', false, 'private', [
                new ReasoningMode('off', 'Off', 'No thinking'),
                new ReasoningMode('deep', 'Deep', 'Think hard'),
            ]),
        ];

        $h->submit('/model');
        $h->down()->enter();
        $screen = $h->screen();
        self::assertStringContainsString('reasoning mode for Expert', $screen);
        self::assertStringContainsString('Off (default)', $screen);

        $h->down()->enter();
        self::assertStringContainsString('tier expert · deep', $h->screen());

        $h->submit('hello');
        self::assertSame([['hello', 'expert']], $h->session->calls('startConversation'));
        self::assertSame(['deep'], $h->session->reasonings);
    }

    public function testATierWithoutReasoningModesIsPickedInOneStep(): void
    {
        $h = $this->connected();
        $h->session->tiers = [new Tier('fast', 'Fast', 'Quick answers', true, 'private', [])];

        $h->submit('/model');
        $h->enter();
        $h->submit('hello');

        self::assertSame([null], $h->session->reasonings);
        self::assertStringNotContainsString('reasoning mode', $h->screen());
    }

    public function testEscapeAtTheReasoningStepAppliesNothing(): void
    {
        $h = $this->connected();
        $h->session->tiers = [
            new Tier('expert', 'Expert', 'Deepest reasoning', true, 'private', [
                new ReasoningMode('off', 'Off', 'No thinking'),
                new ReasoningMode('deep', 'Deep', 'Think hard'),
            ]),
        ];

        $h->submit('/model');
        $h->enter();
        $h->esc();
        $h->submit('hello');

        self::assertSame([['hello', null]], $h->session->calls('startConversation'));
        self::assertSame([null], $h->session->reasonings);
    }

    public function testTheDefaultTierIsPickedFromConfigAndSentWithTheNextConversation(): void
    {
        $h = $this->connected();
        $h->session->tiers = [
            new Tier('fast', 'Fast', 'Quick answers', true, 'private', []),
            new Tier('expert', 'Expert', 'Deepest reasoning', false, 'private', []),
        ];

        $h->submit('/config');
        self::assertStringContainsString('Default tier', $h->screen());
        $h->type(' ');
        self::assertStringContainsString('fast', $h->screen());

        $stored = json_decode((string) file_get_contents($this->root.'/config.json'), true);
        self::assertSame('fast', $stored['default_tier']);

        $h->esc();
        $h->submit('hello');
        self::assertSame('fast', $h->session->calls('startConversation')[0][1]);
    }

    public function testCyclingBackToTheServerDefaultClearsTheStoredTier(): void
    {
        $h = $this->connected();
        $h->session->tiers = [new Tier('fast', 'Fast', 'Quick answers', true, 'private', [])];

        $h->submit('/config');
        $h->type(' ');
        $h->type(' ');

        $stored = json_decode((string) file_get_contents($this->root.'/config.json'), true);
        self::assertArrayNotHasKey('default_tier', $stored);
    }

    private function connected(): TuiHarness
    {
        $this->createWorkspace();

        return TuiHarness::boot($this->root)->connect();
    }
}

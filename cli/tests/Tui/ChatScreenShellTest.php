<?php

declare(strict_types=1);

namespace Ada\Cli\Tests\Tui;

use Ada\Cli\Api\Dto\ConversationSnapshot;
use Ada\Cli\Config\SettingKey;
use Ada\Cli\Sandbox\NoSandbox;
use Ada\Cli\Tests\Tool\WorkspaceFixtureTrait;
use PHPUnit\Framework\TestCase;

/**
 * `!command` typed in the chat.
 */
final class ChatScreenShellTest extends TestCase
{
    use WorkspaceFixtureTrait;

    public function testACommandRunsShowsItsOutputAndStartsNoTurn(): void
    {
        $h = $this->harness();

        $h->submit('!echo hello from the shell');

        self::assertStringContainsString('$ echo hello from the shell', $h->screen());
        self::assertStringContainsString('hello from the shell', $h->screen());
        self::assertSame([], $h->session->calls('startConversation'));
        self::assertSame([], $h->session->calls('sendMessage'));
    }

    public function testTheNextMessageCarriesWhatWasRunOnce(): void
    {
        $h = $this->harness();
        $h->submit('!echo one');
        $h->submit('!sh -c "echo two; exit 3"');

        $h->submit('what do you make of this?');
        $first = (string) $h->session->calls('startConversation')[0][0];
        $h->emit(['type' => 'turn_complete']);
        $h->submit('and now?');

        self::assertStringStartsWith('Commands I ran myself in this terminal', $first);
        self::assertStringContainsString("\$ echo one\none", $first);
        self::assertStringContainsString("two\n[exit 3]", $first);
        self::assertStringEndsWith('what do you make of this?', $first);
        // the transcript shows what was typed, not the note
        self::assertStringNotContainsString('Commands I ran myself', $h->screen());
        self::assertSame('and now?', $h->session->calls('sendMessage')[0][0]);
    }

    public function testACommandWaitsInTheInputWhileATurnRuns(): void
    {
        $h = $this->harness();
        $h->submit('go');

        $h->submit('!echo not now');

        // a turn in flight takes no line at all: the command waits in the input, like a message would
        self::assertStringNotContainsString('$ echo not now', $h->screen());
        self::assertStringContainsString('!echo not now', $h->screen());
    }

    public function testWhatThePolicyRefusesIsRefusedToThePersonToo(): void
    {
        $h = $this->harness();

        $h->submit('!sudo rm -rf /');
        $h->submit('hello');

        self::assertStringContainsString('refused by the policy', $h->screen());
        self::assertSame('hello', $h->session->calls('startConversation')[0][0]);
    }

    public function testAReadOnlySessionOnlyRunsWhatIsProvenHarmless(): void
    {
        $this->createWorkspace();
        $h = TuiHarness::boot($this->root, withTools: true, readOnly: true, sandbox: new NoSandbox())->connect();

        $h->submit('!touch created.txt');
        self::assertStringContainsString('read-only', $h->screen());
        self::assertFileDoesNotExist($this->root.'/created.txt');

        $h->submit('!ls');
        self::assertStringContainsString('$ ls', $h->screen());
    }

    public function testWithoutASandboxThereIsNoShell(): void
    {
        $this->createWorkspace();
        $h = TuiHarness::boot($this->root, withTools: true, readOnly: false)->connect();

        $h->submit('!echo hello');

        self::assertStringContainsString('No shell here', $h->screen());
    }

    public function testTheOutputStaysOnTheMachineWhenTheTierIsPublicAndToolsAreBlockedThere(): void
    {
        $h = $this->harness();
        $h->runtime->settings->set(SettingKey::BlockToolsOnPublicTier, 'on');
        $h->session->nextConversation = new ConversationSnapshot('00000000-0000-4000-8000-000000000001', 1, null, null, null, 'public', 'jwt', ['topic'], [], []);
        $h->submit('first');
        $h->emit(['type' => 'turn_complete']);

        $h->submit('!echo secret-output');
        $h->submit('second');

        self::assertSame('second', $h->session->calls('sendMessage')[0][0]);
        self::assertStringContainsString('was not sent', $h->screen());
    }

    public function testANewConversationForgetsTheCommands(): void
    {
        $h = $this->harness();
        $h->submit('!echo one');

        $h->submit('/new');
        $h->submit('hello');

        self::assertSame('hello', $h->session->calls('startConversation')[0][0]);
    }

    public function testEscapeSequencesInTheOutputNeverReachTheTerminal(): void
    {
        $h = $this->harness();
        $h->terminal->consumeOutput();

        $h->submit('!printf "a\\033]52;c;AAAA\\007b"');
        $h->tui->requestRender(force: true);
        $h->tui->processRender();

        self::assertStringNotContainsString("\x1b]52", $h->terminal->consumeOutput());
    }

    private function harness(): TuiHarness
    {
        $this->createWorkspace();

        return TuiHarness::boot($this->root, withTools: true, readOnly: false, sandbox: new NoSandbox())->connect();
    }
}

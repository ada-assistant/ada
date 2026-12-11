<?php

declare(strict_types=1);

namespace Ada\Cli\Tests\Tui;

use Ada\Cli\Tests\Tool\WorkspaceFixtureTrait;
use Ada\Cli\Tui\Input\InputHistory;
use PHPUnit\Framework\TestCase;

/**
 * ↑/↓, Escape and Ctrl+L as a person uses them.
 */
final class ChatScreenInputTest extends TestCase
{
    use WorkspaceFixtureTrait;

    public function testUpRecallsThePreviousMessageAndDownBringsBackTheDraft(): void
    {
        $h = $this->connected();
        $h->submit('first');
        $h->emit(['type' => 'turn_complete']);

        $h->type('dra')->up();
        self::assertStringContainsString('│ first', $h->screen());
        self::assertStringNotContainsString('│ dra', $h->screen());

        $h->down();
        self::assertStringContainsString('│ dra', $h->screen());
        self::assertStringNotContainsString('│ first', $h->screen());
    }

    public function testDownPastTheNewestEmptiesTheInputWhenThereWasNoDraft(): void
    {
        $h = $this->connected();
        $h->submit('first');
        $h->emit(['type' => 'turn_complete']);

        $h->up();
        self::assertStringContainsString('│ first', $h->screen());

        $h->down();
        self::assertStringNotContainsString('│ first', $h->screen());
        self::assertStringContainsString('Type a message and press Enter', $h->screen());
    }

    public function testTypingAfterARecallStopsTheBrowsing(): void
    {
        $h = $this->connected();
        $h->submit('first');
        $h->emit(['type' => 'turn_complete']);

        $h->up()->type('x');
        self::assertStringContainsString('│ firstx', $h->screen());

        $h->down();
        self::assertStringContainsString('│ firstx', $h->screen());
    }

    public function testASlashCommandIsRecalledWithoutOpeningTheCompletionPanel(): void
    {
        $h = $this->connected();
        $h->submit('/new');

        $h->up();

        self::assertStringContainsString('│ /new', $h->screen());
        self::assertStringNotContainsString('start a new conversation', $h->screen());
    }

    public function testAMultiLineDraftKeepsItsArrows(): void
    {
        $h = $this->connected();
        $h->submit('older');
        $h->emit(['type' => 'turn_complete']);

        $h->type('line one')->shiftEnter()->type('line two')->up();

        self::assertStringNotContainsString('│ older', $h->screen());
        self::assertStringContainsString('line two', $h->screen());
    }

    public function testTheHistorySurvivesARestartAndNeverHoldsAnythingButWhatWasTyped(): void
    {
        $this->createWorkspace();
        $path = $this->root.'/state/history';

        $first = TuiHarness::boot($this->root, history: new InputHistory($path))->connect();
        $first->submit('remember me');
        $first->emit(['type' => 'assistant_final', 'stream_id' => 'x', 'content' => 'ASSISTANT-ANSWER']);

        $second = TuiHarness::boot($this->root, history: new InputHistory($path))->connect();
        $second->up();

        self::assertStringContainsString('│ remember me', $second->screen());
        self::assertStringNotContainsString('ASSISTANT-ANSWER', (string) file_get_contents($path));
    }

    public function testEscapeStopsATurnInFlight(): void
    {
        $h = $this->connected();
        $h->submit('long task');
        $h->emit(['type' => 'assistant_start', 'stream_id' => 's1', 'content' => 'partial']);

        $h->esc();

        self::assertCount(1, $h->session->calls('stopStreaming'));
        self::assertStringContainsString('Stopped', $h->screen());
        self::assertStringContainsString('partial', $h->screen());
        self::assertStringNotContainsString('Generating…', $h->screen());
    }

    public function testEscapeDoesNothingToTheServerWhenIdle(): void
    {
        $h = $this->connected();
        $h->type('draft');

        $h->esc()->esc();

        self::assertSame([], $h->session->calls('stopStreaming'));
        self::assertStringNotContainsString('draft', $h->screen());
    }

    public function testCtrlLClearsTheScreenIncludingTheBannerAndTellsTheServerNothing(): void
    {
        $h = $this->connected();
        $h->submit('hi');
        $h->emit(['type' => 'turn_complete']);
        $calls = \count($h->session->calls);

        $h->ctrlL();

        self::assertStringNotContainsString('│ hi', $h->screen());
        self::assertStringNotContainsString('device test-device', $h->screen());
        self::assertCount($calls, $h->session->calls);
        self::assertStringContainsString('Type a message and press Enter', $h->screen());
    }

    private function connected(): TuiHarness
    {
        $this->createWorkspace();

        return TuiHarness::boot($this->root)->connect();
    }
}

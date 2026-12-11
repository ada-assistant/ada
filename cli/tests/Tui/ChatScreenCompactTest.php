<?php

declare(strict_types=1);

namespace Ada\Cli\Tests\Tui;

use Ada\Cli\Http\ApiProblemException;
use Ada\Cli\Tests\Tool\WorkspaceFixtureTrait;
use PHPUnit\Framework\TestCase;

/**
 * `/compact`.
 */
final class ChatScreenCompactTest extends TestCase
{
    use WorkspaceFixtureTrait;

    public function testItAsksTheSessionAndShowsTheOutcome(): void
    {
        $h = $this->conversation();
        $h->emit(['type' => 'assistant_start', 'stream_id' => 'g', 'content' => '']);
        $h->emit(['type' => 'assistant_final', 'stream_id' => 'g', 'content' => 'Hi', 'usage' => ['context_tokens' => 3_000]]);
        self::assertStringContainsString('ctx 3k', $h->screen());

        $h->submit('/compact');

        self::assertCount(1, $h->session->calls('compact'));
        self::assertStringContainsString('Compacting…', $h->screen());

        $h->emit(['type' => 'cli.compacted', 'folded' => 6]);

        self::assertStringContainsString('Conversation compacted (6 messages folded).', $h->screen());
        self::assertStringNotContainsString('Compacting…', $h->screen());
        self::assertStringNotContainsString('ctx', $h->screen(), 'the size is unknown until the next request');
    }

    public function testASingleMessageIsNotPlural(): void
    {
        $h = $this->conversation();
        $h->submit('/compact');

        $h->emit(['type' => 'cli.compacted', 'folded' => 1]);

        self::assertStringContainsString('(1 message folded)', $h->screen());
    }

    public function testNothingToFoldLeavesTheGaugeAlone(): void
    {
        $h = $this->conversation();
        $h->emit(['type' => 'assistant_start', 'stream_id' => 'g', 'content' => '']);
        $h->emit(['type' => 'assistant_final', 'stream_id' => 'g', 'content' => 'Hi', 'usage' => ['context_tokens' => 3_000]]);
        $h->submit('/compact');

        $h->emit(['type' => 'cli.compacted', 'folded' => 0]);

        self::assertStringContainsString('Nothing to compact: the conversation is short enough.', $h->screen());
        self::assertStringContainsString('ctx 3k', $h->screen());
    }

    public function testAFailureIsShownAndTheScreenIsUsableAgain(): void
    {
        $h = $this->conversation();
        $h->submit('/compact');

        $h->emit(['type' => 'cli.compact_failed', 'message' => "the server said no \e[31m"]);

        self::assertStringContainsString('✗ Could not compact: the server said no', $h->screen());
        self::assertStringNotContainsString("\e[31m", $h->screen());
        self::assertStringNotContainsString('Compacting…', $h->screen());

        $h->submit('/compact');
        self::assertCount(2, $h->session->calls('compact'));
    }

    public function testASessionThatCannotStartItSaysSo(): void
    {
        $h = $this->conversation();
        $h->session->throwOn('compact', new ApiProblemException(409, 'turn_in_progress', 'A turn is running.'));

        $h->submit('/compact');

        self::assertStringContainsString('✗ Could not compact: A turn is running.', $h->screen());
        self::assertStringNotContainsString('Compacting…', $h->screen());
    }

    public function testItIsRefusedWhileATurnRuns(): void
    {
        $this->createWorkspace();
        $h = TuiHarness::boot($this->root)->connect();
        $h->submit('hello');

        $h->submit('/compact');

        self::assertSame([], $h->session->calls('compact'));
        self::assertStringContainsString('Cannot compact while a prompt, a turn or another compaction is in progress', $h->screen());
    }

    public function testItIsRefusedWhileAnotherCompactionRuns(): void
    {
        $h = $this->conversation();
        $h->submit('/compact');

        $h->submit('/compact');

        self::assertCount(1, $h->session->calls('compact'));
        self::assertStringContainsString('Cannot compact while', $h->screen());
    }

    public function testThereIsNothingToCompactBeforeTheFirstMessage(): void
    {
        $this->createWorkspace();
        $h = TuiHarness::boot($this->root)->connect();

        $h->submit('/compact');

        self::assertSame([], $h->session->calls('compact'));
        self::assertStringContainsString('Nothing to compact yet.', $h->screen());
    }

    public function testItIsNotAvailableWhileDisconnected(): void
    {
        $this->createWorkspace();
        $h = TuiHarness::boot($this->root);
        $h->screen->declareDisconnected('https://ada.example.test');

        $h->submit('/compact');

        self::assertStringContainsString('Nothing to compact yet.', $h->screen());
    }

    public function testAMessageTypedMeanwhileWaitsAndComesBackAsADraft(): void
    {
        $h = $this->conversation();
        $h->submit('/compact');

        $h->submit('a question');

        self::assertSame([], $h->session->calls('sendMessage'));
        self::assertStringContainsString('the conversation is being compacted', $h->screen());
        self::assertStringContainsString('a question', $h->screen(), 'the draft is handed back');

        $h->emit(['type' => 'cli.compacted', 'folded' => 2]);
        $h->enter();

        self::assertCount(1, $h->session->calls('sendMessage'));
    }

    private function conversation(): TuiHarness
    {
        $this->createWorkspace();
        $h = TuiHarness::boot($this->root)->connect();
        $h->submit('hello');
        $h->emit(['type' => 'turn_complete']);

        return $h;
    }
}

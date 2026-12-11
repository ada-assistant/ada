<?php

declare(strict_types=1);

namespace Ada\Cli\Tests\Tui;

use Ada\Cli\Api\Dto\ConversationMessage;
use Ada\Cli\Api\Dto\ConversationSnapshot;
use Ada\Cli\Api\Dto\PendingApproval;
use Ada\Cli\Api\Dto\Tier;
use Ada\Cli\Tests\Tool\WorkspaceFixtureTrait;
use PHPUnit\Framework\TestCase;

/**
 * A network that comes and goes: what the person sees, and whether the conversation catches up.
 */
final class ChatScreenNetworkTest extends TestCase
{
    use WorkspaceFixtureTrait;

    public function testALostConnectionIsAnErrorBlockAndAStatusMessage(): void
    {
        $h = $this->connected();

        $h->emit(['type' => 'cli.connection_lost']);

        self::assertStringContainsString('✗ Connection to the server lost — reconnecting…', $h->screen());
        self::assertStringContainsString('connection lost — reconnecting…', $h->lines()[array_key_last($h->lines())] ?? '');
    }

    public function testEachAttemptIsShownWithItsDelay(): void
    {
        $h = $this->connected();
        $h->emit(['type' => 'cli.connection_lost']);

        $h->emit(['type' => 'cli.reconnecting', 'attempt' => 3, 'delay' => 4.0]);

        self::assertStringContainsString('reconnecting (attempt 3, next in 4s)', $h->screen());
    }

    public function testReconnectingWithoutAConversationJustSaysSo(): void
    {
        $h = $this->connected();
        $h->emit(['type' => 'cli.connection_lost']);

        $h->emit(['type' => 'cli.reconnected']);

        self::assertStringContainsString('Reconnected.', $h->screen());
        self::assertSame([], $h->session->calls('refreshConversation'));
    }

    public function testReconnectingReloadsTheConversationAndResumesAWaitingTurn(): void
    {
        $h = $this->connected();
        $h->submit('first question');
        $h->emit(['type' => 'assistant_start', 'stream_id' => 'old', 'content' => 'half an ans']);
        $h->session->nextConversation = $this->snapshot([
            new ConversationMessage(1, 'user', 'first question', null),
            new ConversationMessage(2, 'assistant', 'a complete earlier answer', null),
            new ConversationMessage(3, 'user', 'second question', null),
        ], awaitingReply: true);

        $h->emit(['type' => 'cli.connection_lost']);
        $h->emit(['type' => 'cli.reconnected']);
        $screen = $h->screen();

        self::assertCount(1, $h->session->calls('refreshConversation'));
        self::assertStringContainsString('a complete earlier answer', $screen);
        self::assertStringContainsString('second question', $screen);
        self::assertStringNotContainsString('half an ans', $screen);
        self::assertStringContainsString('Reconnected — conversation reloaded.', $screen);
        self::assertStringContainsString('Generating…', $screen, 'the turn is still running server-side');
    }

    public function testTheAnswerOfAReloadedTurnStillArrives(): void
    {
        $h = $this->connected();
        $h->submit('question');
        $h->session->nextConversation = $this->snapshot([new ConversationMessage(1, 'user', 'question', null)], awaitingReply: true);
        $h->emit(['type' => 'cli.reconnected']);

        $h->emit(['type' => 'assistant_update', 'stream_id' => 'new-stream', 'content' => 'the answer so far']);
        $h->emit(['type' => 'assistant_final', 'stream_id' => 'new-stream', 'content' => 'the whole answer']);
        $h->emit(['type' => 'turn_complete']);

        self::assertSame(1, substr_count($h->screen(), 'the whole answer'));
        self::assertStringNotContainsString('Generating…', $h->screen());
    }

    public function testAStreamOfAnotherTurnIsStillIgnoredWhenNothingWasWaiting(): void
    {
        $h = $this->connected();
        $h->session->nextConversation = $this->snapshot([new ConversationMessage(1, 'user', 'q', null), new ConversationMessage(2, 'assistant', 'done', null)], awaitingReply: false);
        $h->submit('q');
        $h->emit(['type' => 'cli.reconnected']);

        $h->emit(['type' => 'assistant_update', 'stream_id' => 'ghost', 'content' => 'STALE TEXT']);

        self::assertStringNotContainsString('STALE TEXT', $h->screen());
        self::assertStringNotContainsString('Generating…', $h->screen());
    }

    public function testThePickedTierSurvivesAReload(): void
    {
        $h = $this->connected();
        $h->session->tiers = [new Tier('fast', 'Fast', 'Quick', true, 'private', []), new Tier('expert', 'Expert', 'Deep', false, 'private', [])];
        $h->submit('/model');
        $h->down()->enter();
        $h->submit('hello');
        $h->emit(['type' => 'turn_complete']);
        $h->session->nextConversation = $this->snapshot([new ConversationMessage(1, 'user', 'hello', null)]);

        $h->emit(['type' => 'cli.reconnected']);
        $h->submit('again');

        self::assertSame([['again', 'expert']], $h->session->calls('sendMessage'));
    }

    public function testAnApprovalPendingOnTheServerComesBackAfterAReload(): void
    {
        $h = $this->connected();
        $h->submit('write it');
        $h->session->nextConversation = $this->snapshot([new ConversationMessage(1, 'user', 'write it', null)], awaitingReply: true, approvals: [new PendingApproval(9, 'fs_write', 'Write file', 'a.txt', ['path' => 'a.txt', 'content' => 'x'])]);

        $h->emit(['type' => 'cli.reconnected']);

        self::assertStringContainsString('Run this tool call once', $h->screen());
        $h->enter();
        self::assertSame([9], array_column($h->session->calls('decideApproval'), 0));
    }

    public function testAnApprovalOnScreenIsNotDuplicatedByTheReload(): void
    {
        $h = $this->connected();
        $h->submit('write it');
        $approval = ['id' => 9, 'tool_name' => 'fs_write', 'tool_label' => 'Write file', 'arguments_summary' => 'a.txt', 'arguments' => ['path' => 'a.txt', 'content' => 'x']];
        $h->emit(['type' => 'approval_request'] + $approval);
        $h->session->nextConversation = $this->snapshot([new ConversationMessage(1, 'user', 'write it', null)], awaitingReply: true, approvals: [PendingApproval::fromArray($approval)]);

        $h->emit(['type' => 'cli.reconnected']);
        $h->enter();

        self::assertCount(1, $h->session->calls('decideApproval'));
        self::assertStringNotContainsString('Run this tool call once', $h->screen());
    }

    public function testAFailedReloadIsSaidNotThrown(): void
    {
        $h = $this->connected();
        $h->submit('hello');
        $h->session->throwOn('refreshConversation', new \RuntimeException('timeout'));

        $h->emit(['type' => 'cli.reconnected']);

        self::assertStringContainsString('Reconnected, but the conversation could not be reloaded: timeout', $h->screen());
    }

    public function testAStalledTurnThatTheServerAlreadyFinishedIsClosedAndShown(): void
    {
        $h = $this->connected();
        $h->submit('question');
        $h->session->nextConversation = $this->snapshot([
            new ConversationMessage(1, 'user', 'question', null),
            new ConversationMessage(2, 'assistant', 'an answer we never heard', null),
        ]);

        $h->emit(['type' => 'cli.turn_stalled', 'seconds' => 90]);

        self::assertCount(1, $h->session->calls('refreshConversation'));
        self::assertStringContainsString('an answer we never heard', $h->screen());
        self::assertStringNotContainsString('Generating…', $h->screen());
        self::assertStringNotContainsString('No response from the server', $h->screen());
        // the turn is over: the next message goes out
        $h->submit('next');
        self::assertCount(1, $h->session->calls('sendMessage'));
    }

    public function testAStalledTurnStillWaitingOnTheServerSaysSoAndKeepsGoing(): void
    {
        $h = $this->connected();
        $h->submit('question');
        $h->session->nextConversation = $this->snapshot([new ConversationMessage(1, 'user', 'question', null)], awaitingReply: true);

        $h->emit(['type' => 'cli.turn_stalled', 'seconds' => 90]);

        self::assertStringContainsString('✗ No response from the server for 90 s. Press Esc to stop the turn, or /new to start over.', $h->screen());
        self::assertStringContainsString('Generating…', $h->screen());

        $h->esc();
        self::assertCount(1, $h->session->calls('stopStreaming'));
    }

    public function testAStallWhileAnApprovalWaitsIsTheUsersSilenceNotTheServers(): void
    {
        $h = $this->connected();
        $h->submit('write it');
        $h->emit(['type' => 'approval_request', 'id' => 4, 'tool_name' => 'fs_write', 'tool_label' => 'Write file', 'arguments_summary' => 'a.txt', 'arguments' => ['path' => 'a.txt', 'content' => 'x']]);

        $h->emit(['type' => 'cli.turn_stalled', 'seconds' => 90]);

        self::assertSame([], $h->session->calls('refreshConversation'));
        self::assertStringNotContainsString('No response from the server', $h->screen());
    }

    public function testAStallWhenTheServerCannotBeAskedSaysThat(): void
    {
        $h = $this->connected();
        $h->submit('question');
        $h->session->throwOn('refreshConversation', new \RuntimeException('connection refused'));

        $h->emit(['type' => 'cli.turn_stalled', 'seconds' => 90]);

        self::assertStringContainsString('No response from the server for 90 s, and it could not be reached: connection refused', $h->screen());
    }

    public function testAStallWithNoTurnRunningIsIgnored(): void
    {
        $h = $this->connected();

        $h->emit(['type' => 'cli.turn_stalled', 'seconds' => 90]);

        self::assertSame([], $h->session->calls('refreshConversation'));
    }

    public function testAServerErrorIsAnErrorBlock(): void
    {
        $h = $this->connected();
        $h->submit('hi');

        $h->emit(['type' => 'error', 'message' => 'the model is unreachable']);

        self::assertStringContainsString('✗ the model is unreachable', $h->screen());
    }

    public function testAnErrorBlockIsRedAndASystemNoteIsNot(): void
    {
        $h = $this->connected();
        $h->submit('hi');
        $h->emit(['type' => 'error', 'message' => 'the model is unreachable']);

        $h->tui->requestRender(force: true);
        $h->tui->processRender();
        $raw = $h->terminal->consumeOutput();

        self::assertMatchesRegularExpression('/\x1b\[[0-9;]*38;2;229;72;77m[^\x1b]*✗ the model is unreachable/', $raw);
    }

    public function testARepeatingPumpFailureIsOneBlockNotOnePerTick(): void
    {
        $h = $this->connected();

        $h->session->failNextPumpWith(new \RuntimeException('boom'));
        $h->tick();
        $h->session->failNextPumpWith(new \RuntimeException('boom'));
        $h->tick();
        $h->session->failNextPumpWith(new \RuntimeException('boom'));
        $h->tick();

        self::assertSame(1, substr_count($h->screen(), '✗ connection error: boom'));
    }

    public function testAFailureThatComesBackAfterAHealthyTickIsReportedAgain(): void
    {
        $h = $this->connected();

        $h->session->failNextPumpWith(new \RuntimeException('boom'));
        $h->tick();
        $h->tick();
        $h->session->failNextPumpWith(new \RuntimeException('boom'));
        $h->tick();

        self::assertSame(2, substr_count($h->screen(), '✗ connection error: boom'));
    }

    public function testADifferentFailureIsReportedToo(): void
    {
        $h = $this->connected();

        $h->session->failNextPumpWith(new \RuntimeException('first'));
        $h->tick();
        $h->session->failNextPumpWith(new \RuntimeException('second'));
        $h->tick();

        self::assertStringContainsString('✗ connection error: first', $h->screen());
        self::assertStringContainsString('✗ connection error: second', $h->screen());
    }

    /**
     * @param list<ConversationMessage> $messages
     * @param list<PendingApproval>     $approvals
     */
    private function snapshot(array $messages, bool $awaitingReply = false, array $approvals = []): ConversationSnapshot
    {
        return new ConversationSnapshot('00000000-0000-4000-8000-000000000001', 1, 'Chat', 'fast', null, 'private', 'jwt', ['topic'], $messages, $approvals, $awaitingReply);
    }

    private function connected(): TuiHarness
    {
        $this->createWorkspace();

        return TuiHarness::boot($this->root)->connect();
    }
}

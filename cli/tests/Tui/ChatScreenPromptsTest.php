<?php

declare(strict_types=1);

namespace Ada\Cli\Tests\Tui;

use Ada\Cli\Config\SettingKey;
use Ada\Cli\Tests\Tool\WorkspaceFixtureTrait;
use PHPUnit\Framework\TestCase;

/**
 * Approvals and questions through the whole screen: who is shown first, who owns the focus.
 */
final class ChatScreenPromptsTest extends TestCase
{
    use WorkspaceFixtureTrait;

    private const array APPROVAL = ['type' => 'approval_request', 'id' => 5, 'tool_name' => 'fs_write', 'tool_label' => 'Write file', 'arguments_summary' => 'a.txt', 'arguments' => ['path' => 'a.txt', 'content' => 'x']];

    public function testAQuestionBatchWaitsForTheApprovalOnScreen(): void
    {
        $h = $this->connected();
        $h->submit('go');
        $h->emit(self::APPROVAL);
        $this->askAfterTurn($h, [$this->question('Which colour?', ['red', 'blue'], allowOther: false)]);

        self::assertStringContainsString('Run this tool call once', $h->screen());
        self::assertStringNotContainsString('Which colour?', $h->screen());

        $h->enter();

        self::assertStringContainsString('Which colour?', $h->screen());
        self::assertStringNotContainsString('Run this tool call once', $h->screen());
    }

    public function testTheQuestionOpensWhenTheTurnThatAskedIsOverAndStaysOpen(): void
    {
        $h = $this->connected();
        $h->submit('go');

        $h->session->emitQuestion([$this->question('Which colour?', ['red'], allowOther: false)]);
        $h->tick();
        self::assertStringNotContainsString('Which colour?', $h->screen(), 'an answer would start a turn while one is running');

        $h->emit(['type' => 'turn_complete']);
        self::assertStringContainsString('Which colour?', $h->screen());

        $h->tick(3);
        self::assertStringContainsString('Which colour?', $h->screen());
    }

    public function testAnsweringTheLastQuestionSendsTheAnswersAsAMessage(): void
    {
        $h = $this->connected();
        $this->ask($h, [
            $this->question('Which colour?', ['red', 'blue'], allowOther: false),
            $this->question('Which size?', ['S', 'L'], allowOther: false),
        ]);

        $h->down()->enter();
        self::assertStringContainsString('Which size?', $h->screen());
        $h->enter();

        self::assertSame([["Answers to your questions:\n1. Which colour? — blue\n2. Which size? — S", null]], $h->session->calls('sendMessage'));
        self::assertNull($h->session->pendingQuestion());
    }

    public function testRightSwitchesToTheNextQuestion(): void
    {
        $h = $this->connected();
        $this->ask($h, [
            $this->question('Which colour?', ['red'], allowOther: false),
            $this->question('Which size?', ['S'], allowOther: false),
        ]);

        $h->right();

        self::assertStringContainsString('❓ Which size?', $h->screen());
    }

    public function testOtherTakesTheNextTypedLineAsTheAnswer(): void
    {
        $h = $this->connected();
        $this->ask($h, [$this->question('Which colour?', ['red'], allowOther: true)]);

        $h->down()->enter();
        self::assertStringContainsString('Type your answer', $h->screen());

        $h->submit('teal');

        self::assertStringNotContainsString('Type your answer', $h->screen());
        self::assertSame([["Answers to your questions:\n1. Which colour? — Other: teal", null]], $h->session->calls('sendMessage'));
    }

    public function testEscapeDismissesTheQuestionWithoutSendingAnything(): void
    {
        $h = $this->connected();
        $this->ask($h, [$this->question('Which colour?', ['red'], allowOther: false)]);

        $h->esc();

        self::assertStringContainsString('Question dismissed', $h->screen());
        self::assertStringNotContainsString('Which colour?', $h->screen());
        self::assertSame([], $h->session->calls('sendMessage'));
        self::assertNull($h->session->pendingQuestion());
    }

    public function testEscapeWhileTypingAnOtherAnswerLeavesTheInputFree(): void
    {
        $h = $this->connected();
        $this->ask($h, [$this->question('Which colour?', ['red'], allowOther: true)]);
        $h->down()->enter();

        $h->esc();
        $h->submit('hello');

        self::assertSame([['hello', null]], $h->session->calls('sendMessage'), 'the line is a message, not a swallowed answer');
    }

    public function testNewConversationForgetsTheQuestion(): void
    {
        $h = $this->connected();
        $h->session->emitQuestion([$this->question('Which colour?', ['red'], allowOther: false)]);
        $h->tick();

        $h->submit('/new');

        self::assertNull($h->session->pendingQuestion());
    }

    public function testTheQuestionComesBackAfterAReconnection(): void
    {
        $h = $this->connected();
        $h->submit('go');
        $this->askAfterTurn($h, [$this->question('Which colour?', ['red'], allowOther: false)]);
        self::assertStringContainsString('Which colour?', $h->screen());

        $h->emit(['type' => 'cli.reconnected']);

        self::assertStringContainsString('Which colour?', $h->screen());
        self::assertNotNull($h->session->pendingQuestion());
    }

    public function testTheDiffOfAnApprovalIsColoured(): void
    {
        $h = $this->connected();
        file_put_contents($this->root.'/a.txt', "one\ntwo\n");
        $h->submit('go');
        $h->terminal->consumeOutput();

        $h->emit(['type' => 'approval_request', 'id' => 5, 'tool_name' => 'fs_edit', 'tool_label' => 'Edit file', 'arguments_summary' => 'a.txt', 'arguments' => ['path' => 'a.txt', 'old_string' => 'two', 'new_string' => 'deux']]);
        $h->tui->requestRender(force: true);
        $h->tui->processRender();
        $raw = $h->terminal->consumeOutput();

        self::assertStringContainsString("\x1b[31m-two", $raw);
        self::assertStringContainsString("\x1b[32m+deux", $raw);
        self::assertStringContainsString('2 -two', $h->screen());
    }

    public function testAQuestionAsksForAttentionThroughANotification(): void
    {
        $h = $this->connected();
        $h->runtime->settings->set(SettingKey::Notifications, 'prompts');
        $h->terminal->consumeOutput();

        $this->ask($h, [$this->question('Which colour?', ['red'], allowOther: false)]);

        self::assertStringContainsString("\x1b]9;Ada — question: Which colour?\x07", $h->terminal->consumeOutput());
    }

    public function testAnApprovalWithdrawnByTheServerHandsTheFocusBackToTheInput(): void
    {
        $h = $this->connected();
        $h->submit('go');
        $h->emit(self::APPROVAL);

        $h->emit(['type' => 'approval_removed', 'id' => 5]);

        self::assertStringNotContainsString('Run this tool call once', $h->screen());
        $h->type('x');
        self::assertStringContainsString('│ x', $h->screen());
    }

    public function testAQueuedApprovalIsDroppedWithoutEverShowing(): void
    {
        $h = $this->connected();
        $h->submit('go');
        $h->emit(self::APPROVAL);
        $h->emit(['type' => 'approval_request', 'id' => 6, 'tool_name' => 'shell_run', 'tool_label' => 'Run command', 'arguments_summary' => 'ls', 'arguments' => ['command' => 'ls']]);

        $h->emit(['type' => 'approval_removed', 'id' => 6]);
        $h->enter();

        self::assertStringNotContainsString('Run command', $h->screen());
        self::assertSame([5], array_column($h->session->calls('decideApproval'), 0));
    }

    public function testTheLoaderResumesAfterAnApprovalWhileTheTurnRuns(): void
    {
        $h = $this->connected();
        $h->submit('go');
        $h->emit(self::APPROVAL);
        self::assertStringNotContainsString('Generating…', $h->screen());

        $h->enter();

        self::assertStringContainsString('Generating…', $h->screen());
    }

    /**
     * @param list<array{question: string, options: list<string>, allow_other: bool}> $questions
     */
    private function ask(TuiHarness $h, array $questions): void
    {
        $h->submit('go');
        $this->askAfterTurn($h, $questions);
    }

    /**
     * @param list<array{question: string, options: list<string>, allow_other: bool}> $questions
     */
    private function askAfterTurn(TuiHarness $h, array $questions): void
    {
        $h->session->emitQuestion($questions);
        $h->tick();
        $h->emit(['type' => 'turn_complete']);
    }

    /**
     * @param list<string> $options
     *
     * @return array{question: string, options: list<string>, allow_other: bool}
     */
    private function question(string $text, array $options, bool $allowOther): array
    {
        return ['question' => $text, 'options' => $options, 'allow_other' => $allowOther];
    }

    public function testAFreeTextAnswerLeadsToTheNextQuestionWithItsKeys(): void
    {
        $h = $this->connected();
        $this->ask($h, [
            $this->question('Which colour?', ['red'], allowOther: true),
            $this->question('Which size?', ['S', 'L'], allowOther: false),
        ]);

        // "Other…" is the last choice: its answer is typed in the input
        $h->down()->enter();
        $h->type('teal')->enter();
        self::assertStringContainsString('Which size?', $h->screen());
        // the arrows and Enter are the question's again, not the editor's
        $h->down()->enter();

        self::assertSame([["Answers to your questions:\n1. Which colour? — Other: teal\n2. Which size? — L", null]], $h->session->calls('sendMessage'));
    }

    private function connected(): TuiHarness
    {
        $this->createWorkspace();

        return TuiHarness::boot($this->root)->connect();
    }
}

<?php

declare(strict_types=1);

namespace Ada\Cli\Tests\Tui;

use Ada\Cli\Api\Dto\ConversationMessage;
use Ada\Cli\Api\Dto\ConversationSnapshot;
use Ada\Cli\Api\Dto\ConversationSummary;
use Ada\Cli\Http\ApiProblemException;
use Ada\Cli\Tests\Tool\WorkspaceFixtureTrait;
use PHPUnit\Framework\TestCase;

final class ChatScreenResumeTest extends TestCase
{
    use WorkspaceFixtureTrait;

    public function testListsThisDevicesConversationsAndReopensThePickedOne(): void
    {
        $h = $this->connected();
        $h->submit('current topic');
        $h->emit(['type' => 'turn_complete']);
        $this->twoConversations($h);
        $h->session->nextConversation = $this->snapshot('older-uuid', [new ConversationMessage(1, 'user', 'an older question', null), new ConversationMessage(2, 'assistant', 'an older answer', null)]);

        $h->submit('/resume');
        $screen = $h->screen();
        self::assertStringContainsString('Resume a conversation', $screen);
        self::assertStringContainsString('Newest chat', $screen);
        self::assertStringContainsString('Untitled conversation', $screen);
        self::assertStringContainsString('fast · 5 min ago', $screen);

        $h->down()->enter();

        self::assertSame([['older-uuid']], $h->session->calls('resumeConversation'));
        self::assertStringContainsString('an older question', $h->screen());
        self::assertStringContainsString('an older answer', $h->screen());
        self::assertStringNotContainsString('current topic', $h->screen());
        // the picker is gone and the input has the focus again
        self::assertStringNotContainsString('Resume a conversation', $h->screen());
        $h->type('x');
        self::assertStringContainsString('│ x', $h->screen());
    }

    public function testReopensByUuidWithoutAskingTheList(): void
    {
        $h = $this->connected();
        $h->session->nextConversation = $this->snapshot('given-uuid', [new ConversationMessage(1, 'user', 'direct open', null)]);

        $h->submit('/resume given-uuid');

        self::assertSame([['given-uuid']], $h->session->calls('resumeConversation'));
        self::assertSame([], $h->session->calls('recentConversations'));
        self::assertStringContainsString('direct open', $h->screen());
    }

    public function testSaysSoWhenThereIsNothingToResume(): void
    {
        $h = $this->connected();

        $h->submit('/resume');

        self::assertStringContainsString('No conversation on this device yet.', $h->screen());
        self::assertStringNotContainsString('Resume a conversation', $h->screen());
    }

    public function testIsRefusedWithoutASession(): void
    {
        $this->createWorkspace();
        $h = TuiHarness::boot($this->root);
        $h->screen->declareDisconnected('https://ada.example.test');

        $h->submit('/resume');

        self::assertStringContainsString('Cannot resume a conversation: this device is not connected.', $h->screen());
    }

    public function testIsRefusedWhileATurnRuns(): void
    {
        $h = $this->connected();
        $this->twoConversations($h);
        $h->submit('working on it');

        $h->submit('/resume');

        self::assertStringContainsString('Cannot resume a conversation while a prompt or a turn is in progress.', $h->screen());
        self::assertSame([], $h->session->calls('recentConversations'));
    }

    public function testAFailedOpenKeepsTheCurrentConversation(): void
    {
        $h = $this->connected();
        $h->submit('current topic');
        $h->emit(['type' => 'turn_complete']);
        $h->session->throwOn('resumeConversation', new ApiProblemException(404, 'not_found', 'Conversation not found'));

        $h->submit('/resume nope');

        self::assertStringContainsString('Could not resume conversation "nope"', $h->screen());
        self::assertStringContainsString('current topic', $h->screen());
    }

    public function testEscapeClosesThePicker(): void
    {
        $h = $this->connected();
        $this->twoConversations($h);
        $h->submit('/resume');

        $h->esc();

        self::assertStringNotContainsString('Resume a conversation', $h->screen());
        self::assertSame([], $h->session->calls('resumeConversation'));
    }

    public function testTheCompletionPanelOffersItWithAnArgumentSlot(): void
    {
        $h = $this->connected();

        $h->type('/res');
        self::assertStringContainsString('reopen a conversation of this device', $h->screen());

        $h->type("\t");
        self::assertStringContainsString('│ /resume ', $h->screen());
    }

    private function twoConversations(TuiHarness $h): void
    {
        $recent = gmdate(\DATE_ATOM, (int) $h->clock->now() - 300);
        $h->session->conversations = [
            new ConversationSummary('newest-uuid', 2, 'Newest chat', false, 'fast', $recent, $recent),
            new ConversationSummary('older-uuid', 1, null, false, 'fast', $recent, $recent),
        ];
    }

    /**
     * @param list<ConversationMessage> $messages
     */
    private function snapshot(string $uuid, array $messages): ConversationSnapshot
    {
        return new ConversationSnapshot($uuid, 9, 'Chat', 'fast', null, 'private', 'jwt', ['topic'], $messages, []);
    }

    private function connected(): TuiHarness
    {
        $this->createWorkspace();

        return TuiHarness::boot($this->root)->connect();
    }
}

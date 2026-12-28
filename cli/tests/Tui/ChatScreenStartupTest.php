<?php

declare(strict_types=1);

namespace Ada\Cli\Tests\Tui;

use Ada\Cli\Api\Dto\ConversationMessage;
use Ada\Cli\Api\Dto\ConversationSnapshot;
use Ada\Cli\Api\Dto\ConversationSummary;
use Ada\Cli\Auth\Credentials;
use Ada\Cli\Http\SessionRevokedException;
use Ada\Cli\Tests\Tool\WorkspaceFixtureTrait;
use PHPUnit\Framework\TestCase;

/**
 * What `ada "prompt"`, `ada --continue` and `ada --resume` ask of the screen, connected or not.
 */
final class ChatScreenStartupTest extends TestCase
{
    use WorkspaceFixtureTrait;

    public function testAnInitialPromptIsKeptInTheInputWhileDisconnected(): void
    {
        $this->createWorkspace();
        $h = TuiHarness::boot($this->root);
        $h->screen->declareDisconnected('https://ada.example.test');

        $h->screen->requestInitialMessage('explain this repo');

        self::assertStringContainsString('│ explain this repo', $h->screen());
        self::assertSame([], $h->session->calls('startConversation'));
    }

    public function testAServerThatDoesNotAnswerLeavesTheScreenUpAndLoginRetries(): void
    {
        $this->createWorkspace();
        $h = TuiHarness::boot($this->root);
        $credentials = new Credentials('https://ada.example.test', 'device-public-id', 'test-device', 'ada_test-token');
        $h->credentialStore->save($credentials);
        $h->session->throwOn('announce', new \RuntimeException('Connection refused'));

        $h->screen->connectAtStartup($credentials);

        self::assertStringContainsString('Cannot reach https://ada.example.test: Connection refused', $h->screen());
        self::assertNotNull($h->credentialStore->load(), 'an outage must not log the device out');

        $h->session->throwOn('announce', new SessionRevokedException('Session revoked or expired.'));
        $h->submit('/login')->tick();

        self::assertStringContainsString('Session revoked or expired.', $h->screen());
        self::assertNull($h->credentialStore->load());
    }

    public function testAnInitialPromptIsSentOnceConnected(): void
    {
        $this->createWorkspace();
        $h = TuiHarness::boot($this->root)->connect();

        $h->screen->requestInitialMessage('explain this repo');

        self::assertSame([['explain this repo', null]], $h->session->calls('startConversation'));
        self::assertStringContainsString('explain this repo', $h->screen());
    }

    public function testContinueReloadsTheLatestConversationAfterConnecting(): void
    {
        $this->createWorkspace();
        $h = TuiHarness::boot($this->root);
        $h->screen->declareDisconnected('https://ada.example.test');
        $h->session->conversations = [new ConversationSummary('latest', 3, 'Chat', false, 'fast', null, null)];
        $h->session->nextConversation = $this->conversation([new ConversationMessage(1, 'user', 'earlier question', null), new ConversationMessage(2, 'assistant', 'earlier answer', null)]);

        $h->screen->requestContinue();
        self::assertSame([], $h->session->calls('resumeLatestConversation'), 'nothing before a session exists');

        $h->connect();

        self::assertCount(1, $h->session->calls('resumeLatestConversation'));
        self::assertStringContainsString('earlier question', $h->screen());
        self::assertStringContainsString('earlier answer', $h->screen());
    }

    public function testContinueWithNothingToContinueSaysSoAndStartsFresh(): void
    {
        $this->createWorkspace();
        $h = TuiHarness::boot($this->root)->connect();

        $h->screen->requestContinue();

        self::assertStringContainsString('No previous conversation in this folder', $h->screen());
    }

    public function testTheInitialPromptGoesIntoTheContinuedConversation(): void
    {
        $this->createWorkspace();
        $h = TuiHarness::boot($this->root);
        $h->session->conversations = [new ConversationSummary('latest', 3, 'Chat', false, 'fast', null, null)];
        $h->session->nextConversation = $this->conversation([new ConversationMessage(1, 'user', 'earlier question', null)]);
        $h->connect();

        $h->screen->requestContinue();
        $h->screen->requestInitialMessage('and one more thing');

        // the conversation's own tier, never the stored default
        self::assertSame([['and one more thing', 'fast']], $h->session->calls('sendMessage'));
        self::assertSame([], $h->session->calls('startConversation'));
    }

    public function testAConversationStartedInAnotherFolderSaysSoWhenReopened(): void
    {
        $this->createWorkspace();
        $h = TuiHarness::boot($this->root)->connect();
        $h->session->nextConversation = new ConversationSnapshot('u', 1, null, 'fast', null, 'private', 'j', [], [], [], workspace: 'elsewhere');

        $h->submit('/resume 0199a8b0-0000-7000-8000-000000000001');

        self::assertStringContainsString('started in another folder', $h->screen());
    }

    public function testAConversationOfThisFolderReopensWithoutAWarning(): void
    {
        $this->createWorkspace();
        $h = TuiHarness::boot($this->root)->connect();
        $h->session->nextConversation = new ConversationSnapshot('u', 1, null, 'fast', null, 'private', 'j', [], [], [], workspace: 'here');

        $h->submit('/resume 0199a8b0-0000-7000-8000-000000000001');

        self::assertStringNotContainsString('another folder', $h->screen());
    }

    public function testResumeReloadsThatConversation(): void
    {
        $this->createWorkspace();
        $h = TuiHarness::boot($this->root);
        $h->session->nextConversation = $this->conversation([new ConversationMessage(1, 'user', 'pick up here', null)]);
        $h->connect();

        $h->screen->requestResume('that-uuid');

        self::assertSame([['that-uuid']], $h->session->calls('resumeConversation'));
        self::assertStringContainsString('pick up here', $h->screen());
    }

    /**
     * @param list<ConversationMessage> $messages
     */
    private function conversation(array $messages): ConversationSnapshot
    {
        return new ConversationSnapshot('latest', 3, 'Chat', 'fast', null, 'private', 'jwt', ['topic'], $messages, []);
    }
}

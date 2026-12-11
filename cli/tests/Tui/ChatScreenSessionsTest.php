<?php

declare(strict_types=1);

namespace Ada\Cli\Tests\Tui;

use Ada\Cli\Api\Dto\ConversationSnapshot;
use Ada\Cli\Api\Dto\SessionInfo;
use Ada\Cli\Tests\Tool\WorkspaceFixtureTrait;
use PHPUnit\Framework\TestCase;

final class ChatScreenSessionsTest extends TestCase
{
    use WorkspaceFixtureTrait;

    protected function setUp(): void
    {
        $this->createWorkspace();
    }

    protected function tearDown(): void
    {
        $this->tearDownWorkspace();
    }

    public function testAServerWithSessionsNeverAsksForTheLockWhateverTheOtherTerminalDoes(): void
    {
        $asked = 0;
        $h = TuiHarness::boot($this->root, legacyGuard: static function () use (&$asked): string {
            ++$asked;

            return 'another ada is open';
        });

        $h->connect();

        self::assertSame(0, $asked);
        self::assertStringNotContainsString('another ada is open', $h->screen());
        self::assertSame([], $h->session->calls('close'));
    }

    public function testAServerWithoutSessionsKeepsTheOneAtATimeRuleAndStaysDisconnected(): void
    {
        $h = TuiHarness::boot($this->root, legacyGuard: static fn (): string => 'This server cannot run several ada at once and another one is open.');
        $h->session->info = new SessionInfo('https://hub.example.test', 'jwt', ['topic'], 'device-public-id', 'test-device', null);

        $h->connect();

        self::assertStringContainsString('cannot run several ada at once', $h->screen());
        self::assertCount(1, $h->session->calls('close'), 'the announced session is closed again');
        $h->submit('hello');
        self::assertSame([], $h->session->calls('startConversation'));
    }

    public function testAServerWithoutSessionsLetsTheFirstInstanceIn(): void
    {
        $h = TuiHarness::boot($this->root, legacyGuard: static fn (): ?string => null);
        $h->session->info = new SessionInfo('https://hub.example.test', 'jwt', ['topic'], 'device-public-id', 'test-device', null);

        $h->connect();
        $h->submit('hello');

        self::assertCount(1, $h->session->calls('startConversation'));
    }

    public function testResumingAConversationHeldByAnotherTerminalSaysSo(): void
    {
        $h = TuiHarness::boot($this->root)->connect();
        $h->session->nextConversation = new ConversationSnapshot('open-uuid', 1, null, null, null, 'private', 'jwt', ['topic'], [], [], openElsewhere: true);

        $h->submit('/resume open-uuid');

        self::assertStringContainsString('also open in another terminal', $h->screen());
    }

    public function testResumingAFreeConversationSaysNothing(): void
    {
        $h = TuiHarness::boot($this->root)->connect();
        $h->session->nextConversation = new ConversationSnapshot('free-uuid', 1, null, null, null, 'private', 'jwt', ['topic'], [], []);

        $h->submit('/resume free-uuid');

        self::assertStringNotContainsString('another terminal', $h->screen());
    }
}

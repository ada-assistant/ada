<?php

declare(strict_types=1);

namespace Ada\Cli\Tests\Tui;

use Ada\Cli\Http\ApiProblemException;
use Ada\Cli\Tests\Tool\WorkspaceFixtureTrait;
use PHPUnit\Framework\TestCase;

/**
 * `/share` and `/unshare`.
 */
final class ChatScreenShareTest extends TestCase
{
    use WorkspaceFixtureTrait;

    public function testAConversationIsSharedWithTheWebAppAndTakenBack(): void
    {
        $h = $this->conversation();

        $h->submit('/status');
        self::assertStringContainsString('web app: does not see this conversation', $h->screen());

        $h->submit('/share');

        self::assertSame([true], $h->session->calls('shareWithWeb')[0]);
        self::assertStringContainsString('Shared: the web app now lists this conversation', $h->screen());
        $h->submit('/status');
        self::assertStringContainsString('web app: reads this conversation', $h->screen());

        $h->submit('/unshare');

        self::assertSame([false], $h->session->calls('shareWithWeb')[1]);
        self::assertStringContainsString('Not shared: the web app neither lists nor reads this conversation.', $h->screen());
    }

    public function testAServerThatRefusesIsReportedAndNothingIsClaimed(): void
    {
        $h = $this->conversation();
        $h->session->throwOn('shareWithWeb', new ApiProblemException(403, 'forbidden', "Not this device's \e[31m"));

        $h->submit('/share');

        self::assertStringContainsString('✗ Could not share this conversation: Not this device\'s', $h->screen());
        self::assertStringNotContainsString("\e[31m", $h->screen());
        self::assertStringNotContainsString('Shared:', $h->screen());
    }

    public function testThereIsNothingToShareBeforeTheFirstMessage(): void
    {
        $this->createWorkspace();
        $h = TuiHarness::boot($this->root)->connect();

        $h->submit('/share');

        self::assertSame([], $h->session->calls('shareWithWeb'));
        self::assertStringContainsString('No conversation to share yet.', $h->screen());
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

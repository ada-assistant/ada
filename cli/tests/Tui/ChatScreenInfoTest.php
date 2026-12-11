<?php

declare(strict_types=1);

namespace Ada\Cli\Tests\Tui;

use Ada\Cli\Api\Dto\MeInfo;
use Ada\Cli\Http\ApiProblemException;
use Ada\Cli\Tests\Tool\WorkspaceFixtureTrait;
use PHPUnit\Framework\TestCase;

/**
 * `/status` and `/doctor`.
 */
final class ChatScreenInfoTest extends TestCase
{
    use WorkspaceFixtureTrait;

    public function testStatusReportsTheSessionTheAccountAndTheTools(): void
    {
        $this->createWorkspace();
        $h = TuiHarness::boot($this->root, withTools: true)->connect();
        $h->session->me = new MeInfo('Ada Lovelace', 'ada@example.test', 'MacBook', 'darwin-arm64', null);

        $h->submit('/status');
        $screen = $h->screen();

        self::assertStringContainsString('Status', $screen);
        self::assertStringContainsString('server: ada.example.test', $screen);
        self::assertStringContainsString('device: MacBook (darwin-arm64)', $screen);
        self::assertStringContainsString('user: Ada Lovelace', $screen);
        self::assertStringContainsString('root: '.$this->root, $screen);
        self::assertStringContainsString('tools: fs_list, fs_read, fs_search, fs_glob, fs_info, system_info, todo_write, ask_user, plan_propose (read-only)', $screen);
        self::assertStringContainsString('conversation: none yet', $screen);
        self::assertStringContainsString('turn: idle', $screen);
    }

    public function testStatusShowsTheOpenConversationAndARunningTurn(): void
    {
        $this->createWorkspace();
        $h = TuiHarness::boot($this->root)->connect();
        $h->submit('hello');

        $h->submit('/status');

        self::assertStringContainsString('conversation: untitled (00000000-0000-4000-8000-000000000001)', $h->screen());
    }

    public function testStatusWorksWhileDisconnected(): void
    {
        $this->createWorkspace();
        $h = TuiHarness::boot($this->root, withTools: true, readOnly: false);
        $h->screen->declareDisconnected('https://ada.example.test');

        $h->submit('/status');

        self::assertStringContainsString('not connected — type /login', $h->screen());
        self::assertStringContainsString('fs_write', $h->screen());
        self::assertStringNotContainsString('(read-only)', $h->screen());
        self::assertSame([], $h->session->calls('me'));
    }

    public function testAnAvailableUpdateIsAnnouncedInTheBannerAndTheStatus(): void
    {
        $this->createWorkspace();
        $h = TuiHarness::boot($this->root)->connect();

        $h->screen->setAvailableUpdate('1.4.0');
        $h->submit('/status');

        self::assertStringContainsString('ada v1.4.0 is available', $h->screen());
        self::assertStringContainsString('(v1.4.0 is available', $h->screen());
    }

    public function testStatusSurvivesAFailingWhoAmI(): void
    {
        $this->createWorkspace();
        $h = TuiHarness::boot($this->root)->connect();
        $h->session->throwOn('me', new ApiProblemException(500, 'oops', 'the server is down'));

        $h->submit('/status');

        self::assertStringContainsString('user: unavailable (the server is down)', $h->screen());
        self::assertStringContainsString('server: ada.example.test', $h->screen());
    }

    public function testStatusDoesNotWarnADevelopmentBuild(): void
    {
        $this->createWorkspace();
        $h = TuiHarness::boot($this->root)->connect();
        $h->session->me = new MeInfo('Ada', 'a@b.c', 'MacBook', 'darwin-arm64', '99.0.0');

        $h->submit('/status');

        self::assertStringNotContainsString('requires ada-cli', $h->screen());
    }

    public function testDoctorListsTheChecksInTheTranscript(): void
    {
        $this->createWorkspace();
        $h = TuiHarness::boot($this->root)->connect();

        $h->submit('/doctor');

        self::assertStringContainsString('ext-sodium loaded', $h->screen());
        self::assertStringContainsString('Workspace root here:', $h->screen());
    }
}

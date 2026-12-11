<?php

declare(strict_types=1);

namespace Ada\Cli\Tests\Tui;

use Ada\Cli\Config\SettingKey;
use Ada\Cli\Tests\Tool\WorkspaceFixtureTrait;
use PHPUnit\Framework\TestCase;

final class ChatScreenProgramStatusTest extends TestCase
{
    use WorkspaceFixtureTrait;

    private const array APPROVAL = ['type' => 'approval_request', 'id' => 5, 'tool_name' => 'fs_write', 'tool_label' => 'Write file', 'arguments_summary' => 'secret.txt', 'arguments' => ['path' => 'secret.txt', 'content' => 'x']];

    public function testNothingIsReportedBeforeTheFirstTurn(): void
    {
        $h = $this->boot();

        $h->tick(3);

        self::assertSame([], self::statuses($h));
    }

    public function testATurnIsReportedWorkingThenDone(): void
    {
        $h = $this->boot();

        $h->submit('go');
        self::assertSame(['state=working:app=ada:msg=Generating'], self::statuses($h));

        $h->tick(5);
        self::assertSame([], self::statuses($h), 'an unchanged state is not written again');

        $h->emit(['type' => 'turn_complete']);
        self::assertSame(['state=done:app=ada:msg=Ready'], self::statuses($h));
    }

    public function testAFailedTurnIsReportedAsAnError(): void
    {
        $h = $this->boot();
        $h->submit('go');
        self::statuses($h);

        $h->emit(['type' => 'error', 'message' => 'boom']);

        self::assertSame(['state=error:app=ada:msg=Turn failed'], self::statuses($h));
    }

    public function testAnApprovalBlocksTheTurnUntilItIsAnswered(): void
    {
        $h = $this->boot();
        $h->submit('go');
        self::statuses($h);

        $h->emit(self::APPROVAL);
        $blocked = self::statuses($h);
        self::assertSame(['state=blocked:kind=permission:app=ada:msg=Waiting for your approval'], $blocked);

        $h->enter();
        self::assertSame(['state=working:app=ada:msg=Generating'], self::statuses($h));
    }

    public function testWhatTheToolWasAskedNeverLeavesTheWindow(): void
    {
        $h = $this->boot();
        $h->submit('go');
        $h->terminal->consumeOutput();

        $h->emit(self::APPROVAL);

        foreach (self::sequences($h->terminal->consumeOutput()) as $sequence) {
            self::assertStringNotContainsString(base64_encode('secret.txt'), $sequence);
            self::assertStringNotContainsString('secret.txt', self::decode($sequence));
        }
    }

    public function testAStoppedTurnIsNoLongerReportedWorking(): void
    {
        $h = $this->boot();
        $h->submit('go');
        self::statuses($h);

        $h->esc();

        self::assertSame(['state=done:app=ada:msg=Ready'], self::statuses($h));
    }

    public function testAPickerTheUserOpenedIsNotABlock(): void
    {
        $h = $this->boot();

        $h->submit('/model');

        self::assertSame([], self::statuses($h));
    }

    public function testOffSilencesTheStatusToo(): void
    {
        $h = $this->boot('off');

        $h->submit('go');
        $h->emit(self::APPROVAL);
        $h->emit(['type' => 'turn_complete']);

        self::assertSame([], self::statuses($h));
    }

    public function testTheStatusIsClearedWhenTheScreenCloses(): void
    {
        $h = $this->boot();
        $h->submit('go');
        $h->terminal->consumeOutput();

        $h->screen->closeSession();

        self::assertStringContainsString("\x1b]7501;state=clear\x1b\\", $h->terminal->consumeOutput());
    }

    private function boot(string $notifications = 'all'): TuiHarness
    {
        $this->createWorkspace();
        $h = TuiHarness::boot($this->root)->connect();
        $h->runtime->settings->set(SettingKey::Notifications, $notifications);
        $h->terminal->consumeOutput();

        return $h;
    }

    /**
     * @return list<string> the statuses written since the last read, readable
     */
    private static function statuses(TuiHarness $h): array
    {
        return array_map(self::decode(...), self::sequences($h->terminal->consumeOutput()));
    }

    /**
     * @return list<string>
     */
    private static function sequences(string $output): array
    {
        preg_match_all('/\x1b\]7501;([^\x1b]*)\x1b\\\\/', $output, $matches);

        return $matches[1];
    }

    private static function decode(string $sequence): string
    {
        return preg_replace_callback('/msg=([A-Za-z0-9+\/=]+)/', static fn (array $m): string => 'msg='.base64_decode($m[1], true), $sequence) ?? $sequence;
    }
}

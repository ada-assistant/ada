<?php

declare(strict_types=1);

namespace Ada\Cli\Tests\Tui;

use Ada\Cli\Config\SettingKey;
use Ada\Cli\Tests\Tool\WorkspaceFixtureTrait;
use PHPUnit\Framework\TestCase;

final class ChatScreenNotificationsTest extends TestCase
{
    use WorkspaceFixtureTrait;

    private const array APPROVAL = ['type' => 'approval_request', 'id' => 5, 'tool_name' => 'fs_write', 'tool_label' => 'Write file', 'arguments_summary' => 'a.txt', 'arguments' => ['path' => 'a.txt', 'content' => 'x']];

    public function testALongTurnNotifiesWhenItEnds(): void
    {
        $h = $this->turnOf(134.0);

        $h->emit(['type' => 'turn_complete']);

        self::assertStringContainsString("\x1b]9;ada: answer ready (2m 14s)\x07", $h->terminal->consumeOutput());
    }

    public function testAShortTurnStaysSilent(): void
    {
        $h = $this->turnOf(5.0);

        $h->emit(['type' => 'turn_complete']);

        self::assertStringNotContainsString("\x1b]9;", $h->terminal->consumeOutput());
    }

    public function testAFailedTurnNotifiesToo(): void
    {
        $h = $this->turnOf(30.0);

        $h->emit(['type' => 'error', 'message' => 'boom']);

        self::assertStringContainsString("\x1b]9;ada: turn failed (30s)\x07", $h->terminal->consumeOutput());
    }

    public function testATurnThatEndsWithAnApprovalOpenNotifiesOnlyForTheApproval(): void
    {
        $h = $this->turnOf(30.0);

        $h->emit(self::APPROVAL);
        $h->emit(['type' => 'turn_complete']);

        $output = $h->terminal->consumeOutput();
        self::assertSame(1, substr_count($output, "\x1b]9;"));
        self::assertStringNotContainsString('answer ready', $output);
    }

    public function testThePromptsSettingKeepsTheEndOfATurnSilent(): void
    {
        $h = $this->turnOf(30.0, 'prompts');

        $h->emit(['type' => 'turn_complete']);

        self::assertStringNotContainsString("\x1b]9;", $h->terminal->consumeOutput());
    }

    public function testOffSilencesEverything(): void
    {
        $h = $this->turnOf(30.0, 'off');

        $h->emit(self::APPROVAL);
        $h->emit(['type' => 'turn_complete']);

        self::assertStringNotContainsString("\x1b]9;", $h->terminal->consumeOutput());
    }

    public function testTheBellRingsAfterTheNotificationWhenAskedTo(): void
    {
        $h = $this->turnOf(30.0);
        $h->runtime->settings->set(SettingKey::Bell, 'on');

        $h->emit(['type' => 'turn_complete']);

        self::assertStringContainsString("\x1b]9;ada: answer ready (30s)\x07\x07", $h->terminal->consumeOutput());
    }

    private function turnOf(float $seconds, string $notifications = 'all'): TuiHarness
    {
        $this->createWorkspace();
        $h = TuiHarness::boot($this->root)->connect();
        $h->runtime->settings->set(SettingKey::Notifications, $notifications);
        $h->submit('go');
        $h->tick(1, $seconds);
        $h->terminal->consumeOutput();

        return $h;
    }
}

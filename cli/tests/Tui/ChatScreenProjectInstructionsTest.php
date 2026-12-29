<?php

declare(strict_types=1);

namespace Ada\Cli\Tests\Tui;

use Ada\Cli\Tests\Tool\WorkspaceFixtureTrait;
use PHPUnit\Framework\TestCase;

final class ChatScreenProjectInstructionsTest extends TestCase
{
    use WorkspaceFixtureTrait;

    public function testInitAsksTheModelToWriteTheInstructionFile(): void
    {
        $h = $this->connected();

        $h->submit('/init focus on the API');

        $sent = $h->session->calls('startConversation')[0][0] ?? '';
        self::assertStringContainsString('Write the AGENTS.md of this project', $sent);
        self::assertStringContainsString('The user adds: focus on the API', $sent);
        self::assertStringContainsString('/init focus on the API', $h->screen());
    }

    public function testRememberWritesTheNoteItselfAndSendsNothing(): void
    {
        $h = $this->connected();

        $h->submit('/remember the tests run with make test');

        self::assertSame("## Notes\n\n- the tests run with make test\n", file_get_contents($this->root.'/AGENTS.md'));
        self::assertStringContainsString('Added to', $h->screen());
        self::assertCount(0, $h->session->calls('startConversation'));
    }

    public function testRememberWithNothingToRememberSaysSo(): void
    {
        $h = $this->connected();

        $h->submit('/remember');

        self::assertFileDoesNotExist($this->root.'/AGENTS.md');
        self::assertStringContainsString('Nothing to remember', $h->screen());
    }

    public function testAReadOnlySessionWritesNoNote(): void
    {
        $h = $this->connected(readOnly: true);

        $h->submit('/remember something');

        self::assertFileDoesNotExist($this->root.'/AGENTS.md');
        self::assertStringContainsString('read-only', $h->screen());
    }

    private function connected(bool $readOnly = false): TuiHarness
    {
        $this->createWorkspace();

        return TuiHarness::boot($this->root, readOnly: $readOnly)->connect();
    }
}

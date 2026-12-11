<?php

declare(strict_types=1);

namespace Ada\Cli\Tests\Tui;

use Ada\Cli\Tests\Tool\WorkspaceFixtureTrait;
use Ada\Cli\Tui\Input\InputHistory;
use PHPUnit\Framework\TestCase;

final class ChatScreenHistorySearchTest extends TestCase
{
    use WorkspaceFixtureTrait;

    public function testCtrlRFiltersThePastInputsAndEnterPlacesOneInTheInputWithoutSendingIt(): void
    {
        $h = $this->booted(['run the tests', 'fix the login bug', 'commit this']);

        $h->type("\x12");
        self::assertStringContainsString('Search history:', $h->screen());
        self::assertStringContainsString('fix the login bug', $h->screen());

        $h->type('login');
        self::assertStringNotContainsString('commit this', $h->screen());

        $h->enter();
        self::assertStringNotContainsString('Search history:', $h->screen());
        self::assertStringContainsString('fix the login bug', $h->screen());
        self::assertCount(0, $h->session->calls('startConversation'));

        // the focus is back on the input: typing continues the line
        $h->type('!');
        self::assertStringContainsString('fix the login bug!', $h->screen());
    }

    public function testEscapeLeavesTheDraftAsItWas(): void
    {
        $h = $this->booted(['older entry']);

        $h->type('my draft')->type("\x12");
        $h->esc();

        self::assertStringNotContainsString('Search history:', $h->screen());
        self::assertStringContainsString('my draft', $h->screen());

        $h->type('!');
        self::assertStringContainsString('my draft!', $h->screen());
    }

    public function testAnEmptyHistoryOpensNothing(): void
    {
        $h = $this->booted([]);

        $h->type("\x12");

        self::assertStringNotContainsString('Search history:', $h->screen());
    }

    public function testCtrlRIsIgnoredWhileTheSettingsPanelIsOpen(): void
    {
        $h = $this->booted(['older entry']);

        $h->submit('/config');
        $h->type("\x12");

        self::assertStringNotContainsString('Search history:', $h->screen());
    }

    /**
     * @param list<string> $entries
     */
    private function booted(array $entries): TuiHarness
    {
        $this->createWorkspace();
        $history = new InputHistory(null);
        foreach ($entries as $entry) {
            $history->push($entry);
        }

        return TuiHarness::boot($this->root, history: $history)->connect();
    }
}

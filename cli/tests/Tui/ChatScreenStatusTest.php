<?php

declare(strict_types=1);

namespace Ada\Cli\Tests\Tui;

use Ada\Cli\Tests\Tool\WorkspaceFixtureTrait;
use PHPUnit\Framework\TestCase;

/**
 * The status bar and the banner as a person sees them across a conversation.
 */
final class ChatScreenStatusTest extends TestCase
{
    use WorkspaceFixtureTrait;

    public function testTheSecondsAdvanceWhileATurnRunsAndTheSpinnerIsGoneAtRest(): void
    {
        $h = $this->connected();
        self::assertDoesNotMatchRegularExpression('/[⠋⠙⠹⠸⠼⠴⠦⠧⠇⠏]/u', $h->screen());

        $h->submit('hi');
        self::assertMatchesRegularExpression('/Generating… 0s/u', $h->screen());

        $h->tick(1, 7.0);
        self::assertMatchesRegularExpression('/Generating… 7s/u', $h->screen());

        $h->emit(['type' => 'turn_complete']);
        self::assertStringNotContainsString('Generating…', $h->screen());
        self::assertDoesNotMatchRegularExpression('/[⠋⠙⠹⠸⠼⠴⠦⠧⠇⠏]/u', $h->screen());
    }

    public function testTheBarNamesTheServerTheDeviceAndTheTier(): void
    {
        $h = $this->connected();

        self::assertStringContainsString('tier default · '.$this->root.' · ada.example.test · test-device', $h->screen());
    }

    public function testTheExitWarningExpiresOnItsOwn(): void
    {
        $h = $this->connected();

        $h->ctrlC();
        self::assertStringContainsString('⚠ Press ctrl+c again to exit', $h->screen());

        $h->tick(1, 2.5);
        self::assertStringNotContainsString('Press ctrl+c again', $h->screen());
        self::assertStringContainsString('tier default', $h->screen());
    }

    public function testTheBannerTellsWhereTheSessionIsAndComesBackAfterNewButNotAfterClear(): void
    {
        $h = $this->connected();
        self::assertStringContainsString('server ada.example.test · device test-device', $h->screen());
        self::assertStringContainsString('root '.$this->root, $h->screen());

        $h->submit('/clear');
        self::assertStringNotContainsString('server ada.example.test · device test-device', $h->screen());

        $h->submit('/new');
        self::assertStringContainsString('server ada.example.test · device test-device', $h->screen());
    }

    public function testTheBannerFollowsTheTierPick(): void
    {
        $h = $this->connected();
        $h->session->tiers = [
            new \Ada\Cli\Api\Dto\Tier('fast', 'Fast', 'Quick', true, 'private', []),
            new \Ada\Cli\Api\Dto\Tier('open', 'Open', 'Public model', false, 'public', []),
        ];

        $h->submit('/model');
        $h->down()->enter();

        self::assertStringContainsString('tier open (public)', $h->screen());
    }

    public function testTheBannerSaysNotConnectedWhileDisconnected(): void
    {
        $this->createWorkspace();
        $h = TuiHarness::boot($this->root);
        $h->screen->declareDisconnected('https://ada.example.test');

        self::assertStringContainsString('not connected', $h->screen());
        self::assertStringNotContainsString(' · device ', $h->screen());
    }

    private function connected(): TuiHarness
    {
        $this->createWorkspace();

        return TuiHarness::boot($this->root)->connect();
    }
}

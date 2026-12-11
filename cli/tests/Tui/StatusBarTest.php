<?php

declare(strict_types=1);

namespace Ada\Cli\Tests\Tui;

use Ada\Cli\Tests\Support\FrozenClock;
use Ada\Cli\Tui\StatusBar;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Tui\Widget\TextWidget;

final class StatusBarTest extends TestCase
{
    private TextWidget $widget;
    private FrozenClock $clock;
    private string|false $previousHome = false;

    protected function setUp(): void
    {
        $this->previousHome = getenv('HOME');
    }

    protected function tearDown(): void
    {
        false === $this->previousHome ? putenv('HOME') : putenv('HOME='.$this->previousHome);
    }

    public function testIdleShowsTheTierTheRootTheServerHostAndTheDevice(): void
    {
        $bar = $this->bar();
        $bar->setConnection('https://ada.example.test:8443', 'macbook', true);
        $bar->setTier('expert');
        $bar->refresh();

        self::assertSame('tier expert · /work/project · ada.example.test · macbook', $this->widget->getText());
    }

    public function testRunningBackgroundTasksAreCountedBeforeTheRootAndForgottenAtZero(): void
    {
        $bar = $this->bar();
        $bar->setConnection('https://ada.example.test', 'macbook', true);

        $bar->setBackgroundTasks(1);
        $bar->refresh();
        self::assertSame('tier default · 1 background task · /work/project · ada.example.test · macbook', $this->widget->getText());

        $bar->setBackgroundTasks(3);
        $bar->refresh();
        self::assertStringContainsString('3 background tasks', $this->widget->getText());

        $bar->setBackgroundTasks(0);
        $bar->refresh();
        self::assertStringNotContainsString('background', $this->widget->getText());
    }

    public function testTheContextSitsBetweenTheTierAndTheRoot(): void
    {
        $bar = $this->bar();
        $bar->setConnection('https://ada.example.test', 'macbook', true);
        $bar->setTier('expert');
        $bar->setContext(14_200, 22_000);
        $bar->refresh();

        self::assertSame('tier expert · ctx 14k/22k · /work/project · ada.example.test · macbook', $this->widget->getText());
    }

    public function testTheContextIsFlaggedFromEightyPercent(): void
    {
        $bar = $this->bar();
        $bar->setContext(6_399, 8_000);
        $bar->refresh();
        self::assertStringContainsString('tier default · ctx 6.4k/8k', $this->widget->getText());

        $bar->setContext(6_400, 8_000);
        $bar->refresh();
        self::assertStringContainsString('tier default · ⚠ ctx 6.4k/8k', $this->widget->getText());
    }

    public function testWithoutACeilingOnlyTheSizeShows(): void
    {
        $bar = $this->bar();
        $bar->setContext(900);
        $bar->refresh();

        self::assertStringContainsString('tier default · ctx 900 ·', $this->widget->getText());
    }

    public function testNothingShowsWhileTheContextIsUnknown(): void
    {
        $bar = $this->bar();
        $bar->setContext(5_000, 22_000);
        $bar->setContext(null);
        $bar->refresh();

        self::assertStringNotContainsString('ctx', $this->widget->getText());
    }

    public function testShowsTheReasoningModeNextToTheTier(): void
    {
        $bar = $this->bar();
        $bar->setConnection('https://ada.example.test:8443', 'macbook', true);
        $bar->setTier('expert', 'deep');
        $bar->refresh();

        self::assertSame('tier expert · deep · /work/project · ada.example.test · macbook', $this->widget->getText());
    }

    public function testReportsAKnownServerAsNotConnected(): void
    {
        $bar = $this->bar();
        $bar->setConnection('https://ada.example.test', null, false);
        $bar->refresh();

        self::assertSame('tier default · /work/project · ada.example.test · not connected', $this->widget->getText());
    }

    public function testReportsNoServerAtAll(): void
    {
        $bar = $this->bar();
        $bar->refresh();

        self::assertSame('tier default · /work/project · not connected', $this->widget->getText());
    }

    public function testTheHomeDirectoryIsAbbreviated(): void
    {
        putenv('HOME=/Users/ada');
        $bar = new StatusBar($this->widget = new TextWidget(''), $this->clock = new FrozenClock(), '/Users/ada/www/foo');

        $bar->refresh();
        self::assertSame('tier default · ~/www/foo · not connected', $this->widget->getText());

        // a sibling directory that merely starts with the same letters is not under $HOME
        $other = new StatusBar($this->widget = new TextWidget(''), $this->clock, '/Users/adamant/foo');
        $other->refresh();
        self::assertSame('tier default · /Users/adamant/foo · not connected', $this->widget->getText());
    }

    public function testAnActivityLeadsTheLineWithASpinnerAndTheSecondsElapsed(): void
    {
        $bar = $this->bar();
        $bar->refresh();

        $bar->startActivity('Generating…');
        self::assertSame('⠋ Generating… 0s · tier default · /work/project · not connected', $this->widget->getText());

        $this->clock->advance(12.0);
        $bar->tick();
        self::assertMatchesRegularExpression('/^[⠋⠙⠹⠸⠼⠴⠦⠧⠇⠏] Generating… 12s · tier default/u', $this->widget->getText());
    }

    public function testTheSpinnerAdvancesEvery80Milliseconds(): void
    {
        $bar = $this->bar();
        $bar->startActivity('Generating…');
        $first = mb_substr($this->widget->getText(), 0, 1);

        $this->clock->advance(0.04);
        $bar->tick();
        self::assertSame($first, mb_substr($this->widget->getText(), 0, 1), 'still the same frame');

        $this->clock->advance(0.05);
        $bar->tick();
        self::assertNotSame($first, mb_substr($this->widget->getText(), 0, 1));
    }

    public function testAMinuteIsShownAsMinutesAndSeconds(): void
    {
        $bar = $this->bar();
        $bar->startActivity('Generating…');

        $this->clock->advance(65.0);
        $bar->tick();

        self::assertStringContainsString('1m 05s', $this->widget->getText());
    }

    public function testNoSpinnerAtRestOrOnceTheActivityStops(): void
    {
        $bar = $this->bar();
        $bar->refresh();
        self::assertDoesNotMatchRegularExpression('/[⠋⠙⠹⠸⠼⠴⠦⠧⠇⠏]/u', $this->widget->getText());

        $bar->startActivity('Generating…');
        $bar->stopActivity();

        self::assertSame('tier default · /work/project · not connected', $this->widget->getText());
    }

    public function testRelabellingKeepsTheClockButNeverStartsAnActivity(): void
    {
        $bar = $this->bar();
        $bar->relabelActivity('Using Web search…');
        self::assertStringNotContainsString('Using', $this->widget->getText());

        $bar->startActivity('Generating…');
        $this->clock->advance(5.0);
        $bar->relabelActivity('Using Web search…');

        self::assertStringContainsString('Using Web search… 5s', $this->widget->getText());
    }

    public function testAFlashReplacesTheLineUntilTheNextRefreshWhileTheActivityCountsOn(): void
    {
        $bar = $this->bar();
        $bar->startActivity('Generating…');

        $bar->flash('Stopped');
        $this->clock->advance(90.0);
        $bar->tick();
        self::assertSame('Stopped', $this->widget->getText());

        $bar->refresh();
        self::assertStringContainsString('Generating… 1m 30s', $this->widget->getText());
    }

    public function testAFlashWithATtlExpiresOnItsOwn(): void
    {
        $bar = $this->bar();
        $bar->refresh();

        $bar->flash('Press ctrl+c again to exit', ttl: 2.0);
        $this->clock->advance(1.9);
        $bar->tick();
        self::assertSame('Press ctrl+c again to exit', $this->widget->getText());

        $this->clock->advance(0.2);
        $bar->tick();
        self::assertStringContainsString('tier default', $this->widget->getText());
    }

    public function testControlBytesInTheServerNameNeverReachTheWidget(): void
    {
        $bar = $this->bar();
        $bar->setConnection("evil\x1b]52;c;x\x07.test", "dev\x1bice", true);
        $bar->refresh();

        self::assertStringNotContainsString("\x1b", $this->widget->getText());
        self::assertStringNotContainsString("\x07", $this->widget->getText());
    }

    private function bar(): StatusBar
    {
        $this->widget = new TextWidget('');
        $this->clock = new FrozenClock();

        return new StatusBar($this->widget, $this->clock, '/work/project');
    }
}

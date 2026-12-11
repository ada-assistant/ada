<?php

declare(strict_types=1);

namespace Ada\Cli\Tests\Tui;

use Ada\Cli\Tui\WelcomeBanner;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Tui\Terminal\VirtualTerminal;
use Symfony\Component\Tui\Tui;

final class WelcomeBannerTest extends TestCase
{
    public function testShowsTheReasoningModeNextToTheTier(): void
    {
        $text = $this->render(static function (WelcomeBanner $banner): void {
            $banner->update('https://ada.example.org', 'macbook', 'expert', false, 'deep');
        });

        self::assertStringContainsString('tier expert · deep (private)', $text);
    }

    public function testShowsTheVersionTheServerTheRootAndTheTier(): void
    {
        $text = $this->render(static function (WelcomeBanner $banner): void {
            $banner->update('https://ada.example.org', 'macbook', 'expert', false);
        });

        self::assertStringContainsString('ada v', $text);
        self::assertStringContainsString('server ada.example.org · device macbook', $text);
        self::assertStringContainsString('root /work/project', $text);
        self::assertStringContainsString('tier expert (private)', $text);
        self::assertStringContainsString('╭', $text);
    }

    public function testSaysWhenNotConnectedAndFlagsAPublicTier(): void
    {
        $disconnected = $this->render(static function (WelcomeBanner $banner): void {
            $banner->update(null, null, null, false);
        });
        self::assertStringContainsString('not connected', $disconnected);
        self::assertStringContainsString('tier default', $disconnected);
        self::assertStringNotContainsString('(private)', $disconnected);

        $public = $this->render(static function (WelcomeBanner $banner): void {
            $banner->update('https://ada.example.org', 'macbook', 'fast', true);
        });
        self::assertStringContainsString('tier fast (public)', $public);
    }

    public function testAnnouncesANewerRelease(): void
    {
        $with = $this->render(static function (WelcomeBanner $banner): void {
            $banner->update(null, null, null, false, null, '1.4.0');
        });
        self::assertStringContainsString('ada v1.4.0 is available', $with);
        self::assertStringContainsString('ada --update', $with);

        $without = $this->render(static function (WelcomeBanner $banner): void {
            $banner->update(null, null, null, false);
        });
        self::assertStringNotContainsString('is available', $without);
    }

    private function render(\Closure $configure): string
    {
        $terminal = new VirtualTerminal(80, 24);
        $tui = new Tui(terminal: $terminal);
        $banner = new WelcomeBanner('/work/project');
        $configure($banner);
        $tui->add($banner->widget());
        $tui->start();
        $tui->requestRender(force: true);
        $tui->processRender();

        return preg_replace('/\s+/', ' ', preg_replace('/\x1b(\[[0-9;?]*[ -\/]*[@-~]|\][^\x07]*\x07)/', '', $terminal->consumeOutput()) ?? '') ?? '';
    }
}

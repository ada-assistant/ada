<?php

declare(strict_types=1);

namespace Ada\Cli\Tests\Tui;

use Ada\Cli\Tui\Transcript\BlockRole;
use Ada\Cli\Tui\Transcript\Transcript;
use Ada\Cli\Tui\WelcomeBanner;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Tui\Widget\ContainerWidget;

final class TranscriptTest extends TestCase
{
    private ContainerWidget $container;
    private WelcomeBanner $welcome;

    public function testStartsWithTheWelcomeBanner(): void
    {
        $transcript = $this->transcript();

        self::assertSame([], $transcript->blocks());
        self::assertSame([$this->welcome->widget()], $this->container->all());
    }

    public function testBlocksKeepTheirRoleAndTheirOrder(): void
    {
        $transcript = $this->transcript();

        $transcript->addUser('hi');
        $transcript->addAssistant('hello');
        $transcript->addSystem('_note_');
        $transcript->addError('✗ boom');

        self::assertSame(
            [BlockRole::User, BlockRole::Assistant, BlockRole::System, BlockRole::Error],
            array_map(static fn ($block) => $block->role, $transcript->blocks()),
        );
        self::assertCount(5, $this->container->all());
    }

    public function testAddingABlockNeverReplacesTheWidgetsOfEarlierOnes(): void
    {
        $transcript = $this->transcript();
        $transcript->addUser('hi');
        $first = $transcript->blocks()[0]->widget;

        $transcript->addAssistant('hello');

        self::assertSame($first, $transcript->blocks()[0]->widget);
        self::assertContains($first, $this->container->all());
    }

    public function testTheStreamIsOneWidgetUpdatedInPlaceThenFrozenAsABlock(): void
    {
        $transcript = $this->transcript();

        $transcript->setStream('Hel');
        $widget = $this->container->all()[1];
        $transcript->setStream('Hello');

        self::assertCount(2, $this->container->all());
        self::assertSame($widget, $this->container->all()[1]);
        self::assertTrue($transcript->hasStream());
        self::assertSame([], $transcript->blocks());

        $transcript->commitStream();

        self::assertFalse($transcript->hasStream());
        self::assertSame($widget, $transcript->blocks()[0]->widget);
        self::assertSame('Hello', $transcript->blocks()[0]->text);
        self::assertSame(BlockRole::Assistant, $transcript->blocks()[0]->role);
    }

    public function testAnEmptyStreamDropsTheWidget(): void
    {
        $transcript = $this->transcript();
        $transcript->setStream('partial');

        $transcript->setStream('');

        self::assertFalse($transcript->hasStream());
        self::assertCount(1, $this->container->all());
    }

    public function testABlockAddedMidStreamStaysAboveTheStream(): void
    {
        $transcript = $this->transcript();
        $transcript->setStream('streaming');
        $stream = $this->container->all()[1];

        $transcript->addSystem('_✓ approved_');

        $children = $this->container->all();
        self::assertSame($stream, $children[2]);
        self::assertSame($transcript->blocks()[0]->widget, $children[1]);
    }

    public function testClearKeepsOrDropsTheWelcomeBanner(): void
    {
        $transcript = $this->transcript();
        $transcript->addUser('hi');
        $transcript->setStream('partial');

        $transcript->clear(keepWelcome: true);

        self::assertSame([$this->welcome->widget()], $this->container->all());
        self::assertSame([], $transcript->blocks());
        self::assertFalse($transcript->hasStream());

        $transcript->clear(keepWelcome: false);

        self::assertSame([], $this->container->all());
    }

    public function testAToolLineIsUpdatedInPlaceWhenTheCallEnds(): void
    {
        $transcript = $this->transcript();

        $transcript->beginTool('fs_read', 'fs_read', 'a.txt');
        $widget = $transcript->toolBlocks()[0]->widget();
        self::assertTrue($transcript->toolBlocks()[0]->isRunning());
        self::assertCount(2, $this->container->all());

        $transcript->finishTool('fs_read', '3 lines', false, 5.0);

        self::assertSame($widget, $transcript->toolBlocks()[0]->widget());
        self::assertCount(2, $this->container->all());
        self::assertFalse($transcript->toolBlocks()[0]->isRunning());
        self::assertStringContainsString('3 lines', $widget->getText());
    }

    public function testFinishingAToolEndsTheMostRecentRunningCallWithThatKey(): void
    {
        $transcript = $this->transcript();
        $transcript->beginTool('fs_read', 'fs_read', 'a.txt');
        $transcript->finishTool('fs_read', '1 line', false);
        $transcript->beginTool('fs_read', 'fs_read', 'b.txt');

        $transcript->finishTool('fs_read', '2 lines', false);
        $transcript->finishTool('fs_read', 'ignored', false);

        self::assertStringContainsString('1 line', $transcript->toolBlocks()[0]->widget()->getText());
        self::assertStringContainsString('2 lines', $transcript->toolBlocks()[1]->widget()->getText());
    }

    public function testARunningToolShowsItsLastLinesAndDropsThemWhenItEnds(): void
    {
        $transcript = $this->transcript();
        $transcript->beginTool('shell_run', 'shell_run', 'make');
        $widget = $transcript->toolBlocks()[0]->widget();

        $transcript->progressTool('shell_run', ['compiling', "\x1b[31mwarning\x1b[0m"]);

        self::assertStringContainsString('│ compiling', $widget->getText());
        self::assertStringNotContainsString("\x1b[31m", $widget->getText());

        $transcript->finishTool('shell_run', 'exit 0', false, 5.0);

        self::assertStringNotContainsString('compiling', $widget->getText());
        self::assertStringContainsString('└ exit 0', $widget->getText());

        $transcript->progressTool('shell_run', ['late']);
        self::assertStringNotContainsString('late', $widget->getText());
    }

    public function testAToolLineAddedMidStreamStaysAboveTheStream(): void
    {
        $transcript = $this->transcript();
        $transcript->setStream('streaming');
        $stream = $this->container->all()[1];

        $transcript->beginTool('fs_read', 'fs_read', null);

        self::assertSame($stream, $this->container->all()[2]);
    }

    public function testClearForgetsTheToolCalls(): void
    {
        $transcript = $this->transcript();
        $transcript->beginTool('fs_read', 'fs_read', null);

        $transcript->clear(keepWelcome: true);

        self::assertSame([], $transcript->toolBlocks());
    }

    private function transcript(): Transcript
    {
        $this->container = new ContainerWidget();
        $this->welcome = new WelcomeBanner();

        return new Transcript($this->container, $this->welcome);
    }
}

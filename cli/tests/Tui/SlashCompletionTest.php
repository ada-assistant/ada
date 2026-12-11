<?php

declare(strict_types=1);

namespace Ada\Cli\Tests\Tui;

use Ada\Cli\Policy\DenyList;
use Ada\Cli\Policy\PathGuard;
use Ada\Cli\Policy\Workspace;
use Ada\Cli\Tui\Completion\CompletionAction;
use Ada\Cli\Tui\Completion\SlashCompletion;
use Ada\Cli\Tui\Screen\ChatLayout;
use Ada\Cli\Tui\Slash\CustomCommands;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Tui\Input\KeyParser;
use Symfony\Component\Tui\Terminal\VirtualTerminal;
use Symfony\Component\Tui\Tui;

final class SlashCompletionTest extends TestCase
{
    private SlashCompletion $completion;

    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir().'/ada-cli-completion-'.bin2hex(random_bytes(4));
        mkdir($this->dir.'/user', 0777, true);
        file_put_contents($this->dir.'/user/logbook.md', "---\ndescription: Write the log\n---\nLog \$ARGUMENTS");
        $layout = new ChatLayout(new Tui(terminal: new VirtualTerminal(80, 24)), [], 3);
        $this->completion = new SlashCompletion($layout, new CustomCommands(new PathGuard(Workspace::open($this->dir), new DenyList()), $this->dir.'/user'));
    }

    protected function tearDown(): void
    {
        @unlink($this->dir.'/user/logbook.md');
        @rmdir($this->dir.'/user');
        @rmdir($this->dir);
    }

    public function testCustomCommandsAreSuggestedAfterTheBuiltInOnesWithTheirOrigin(): void
    {
        $this->completion->sync('/lo', inputCaptured: false);

        $names = [];
        do {
            $suggestion = $this->completion->selected();
            $names[] = $suggestion?->name;
            $this->completion->handleKey("\x1b[B", new KeyParser());
        } while (\count($names) < 4 && 'logbook' !== $suggestion?->name);

        self::assertContains('logbook', $names);
        $this->completion->sync('/logb', inputCaptured: false);
        $custom = $this->completion->selected();
        self::assertSame('logbook', $custom?->name);
        self::assertSame('user', $custom->source);
        self::assertTrue($custom->takesArgument);
    }

    public function testOpensOnACommandPrefixAndClosesOnceAnArgumentIsTyped(): void
    {
        $this->completion->sync('/lo', inputCaptured: false);
        self::assertTrue($this->completion->isOpen());
        self::assertSame('login', $this->completion->selected()?->name);

        $this->completion->sync('/login https://ada', inputCaptured: false);
        self::assertFalse($this->completion->isOpen());
    }

    public function testStaysClosedOnAPlainMessageAnUnknownPrefixOrACapturedInput(): void
    {
        $this->completion->sync('hello', inputCaptured: false);
        self::assertFalse($this->completion->isOpen());

        $this->completion->sync('/zzz', inputCaptured: false);
        self::assertFalse($this->completion->isOpen());

        $this->completion->sync('/lo', inputCaptured: true);
        self::assertFalse($this->completion->isOpen());
    }

    public function testTabFillsAndEnterSubmitsAndBothCloseThePanel(): void
    {
        $parser = new KeyParser();

        $this->completion->sync('/lo', inputCaptured: false);
        self::assertSame(CompletionAction::Fill, $this->completion->handleKey("\t", $parser));
        self::assertFalse($this->completion->isOpen());
        self::assertSame('login', $this->completion->selected()?->name);

        $this->completion->sync('/lo', inputCaptured: false);
        self::assertSame(CompletionAction::Submit, $this->completion->handleKey("\r", $parser));
        self::assertFalse($this->completion->isOpen());
    }

    public function testArrowsMoveTheSelectionWithoutClosing(): void
    {
        $parser = new KeyParser();
        $this->completion->sync('/', inputCaptured: false);
        $first = $this->completion->selected();

        self::assertSame(CompletionAction::Consumed, $this->completion->handleKey("\x1b[B", $parser));

        self::assertTrue($this->completion->isOpen());
        self::assertNotSame($first, $this->completion->selected());
    }

    public function testIgnoresKeysWhileClosedAndLetsOtherKeysThrough(): void
    {
        $parser = new KeyParser();
        self::assertNull($this->completion->handleKey("\t", $parser));

        $this->completion->sync('/lo', inputCaptured: false);
        self::assertNull($this->completion->handleKey('x', $parser));
        self::assertTrue($this->completion->isOpen());
    }
}

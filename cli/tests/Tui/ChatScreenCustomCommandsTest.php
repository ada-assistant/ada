<?php

declare(strict_types=1);

namespace Ada\Cli\Tests\Tui;

use Ada\Cli\Tests\Tool\WorkspaceFixtureTrait;
use Ada\Cli\Tui\Input\InputHistory;
use PHPUnit\Framework\TestCase;

final class ChatScreenCustomCommandsTest extends TestCase
{
    use WorkspaceFixtureTrait;

    public function testACustomCommandSendsItsExpandedPromptAndShowsWhatIsSent(): void
    {
        $h = $this->connected();

        $h->submit('/fix login bug');

        $sent = $h->session->calls('startConversation');
        self::assertSame('Fix the login bug please. See @Foo.php', $this->body($sent[0][0] ?? ''));
        self::assertStringContainsString('/fix login bug', $h->screen());
        self::assertStringContainsString('is a project command; ada receives', $h->screen());
        self::assertStringContainsString('Fix the login bug please', $h->screen());
    }

    public function testTheMentionsOfTheExpandedPromptAreAttached(): void
    {
        $h = $this->connected();

        $h->submit('/fix x');

        self::assertStringContainsString('Files mentioned: Foo.php', $h->session->calls('startConversation')[0][0] ?? '');
    }

    public function testThePanelListsTheCommandWithItsOriginAndTabFillsIt(): void
    {
        $h = $this->connected();

        $h->type('/fi');
        self::assertStringContainsString('Fix something · custom, project', $h->screen());

        $h->tab();
        self::assertStringContainsString('/fix ', $h->screen());
        self::assertCount(0, $h->session->calls('startConversation'));
    }

    public function testHelpListsTheCustomCommands(): void
    {
        $h = $this->connected();

        $h->submit('/help');

        self::assertStringContainsString('Custom commands', $h->screen());
        self::assertStringContainsString('/fix', $h->screen());
        self::assertStringContainsString('(project)', $h->screen());
    }

    public function testARefusedSendGivesTheTypedLineBack(): void
    {
        $this->createWorkspace();
        $this->seed();
        $h = TuiHarness::boot($this->root, userCommandsDir: $this->root.'/home');

        $h->submit('/fix it');

        self::assertCount(0, $h->session->calls('startConversation'));
        self::assertStringContainsString('not connected', $h->screen());
        self::assertStringContainsString('/fix it', $h->screen());
    }

    public function testTheTypedLineIsWhatTheHistoryKeeps(): void
    {
        $this->createWorkspace();
        $this->seed();
        $history = new InputHistory(null);
        $h = TuiHarness::boot($this->root, history: $history, userCommandsDir: $this->root.'/home')->connect();

        $h->submit('/fix it');

        self::assertSame(['/fix it'], $history->all());
    }

    private function connected(): TuiHarness
    {
        $this->createWorkspace();
        $this->seed();

        return TuiHarness::boot($this->root, userCommandsDir: $this->root.'/home')->connect();
    }

    private function seed(): void
    {
        mkdir($this->root.'/.agents/commands', 0777, true);
        file_put_contents($this->root.'/Foo.php', '<?php');
        file_put_contents($this->root.'/.agents/commands/fix.md', "---\ndescription: Fix something\n---\nFix the \$ARGUMENTS please. See @Foo.php");
    }

    private function body(string $message): string
    {
        return substr($message, (int) strrpos($message, "\n\n") + 2);
    }
}

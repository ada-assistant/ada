<?php

declare(strict_types=1);

namespace Ada\Cli\Tests\Tui;

use Ada\Cli\Tests\Tool\WorkspaceFixtureTrait;
use PHPUnit\Framework\TestCase;

final class ChatScreenMentionsTest extends TestCase
{
    use WorkspaceFixtureTrait;

    public function testTypingAnAtOpensThePanelAndEnterInsertsThePathBeforeAnythingIsSent(): void
    {
        $h = $this->connected();

        $h->type('look at @Fo');
        self::assertStringContainsString('@Foo.php', $h->screen());

        $h->enter();
        self::assertCount(0, $h->session->calls('startConversation'));
        self::assertStringContainsString('look at @Foo.php', $h->screen());

        $h->enter();
        $sent = $h->session->calls('startConversation');
        self::assertSame("Files mentioned: Foo.php\n\nlook at @Foo.php ", $sent[0][0] ?? null);
    }

    public function testTabInsertsADirectoryAndKeepsThePanelOpenOnItsContent(): void
    {
        $h = $this->connected();

        $h->type('@sr')->tab();

        self::assertStringContainsString('@src/Bar.php', $h->screen());
    }

    public function testEscapeClosesThePanelAndKeepsTheInput(): void
    {
        $h = $this->connected();

        $h->type('look @Fo')->esc();

        self::assertStringNotContainsString('@Foo.php', preg_replace('/look @Fo/', '', $h->screen()) ?? '');
        self::assertStringContainsString('look @Fo', $h->screen());
    }

    public function testTheSlashAndTheFilePanelsNeverOpenTogether(): void
    {
        $h = $this->connected();

        $h->type('/he');
        self::assertStringContainsString('show this message', $h->screen());
        $h->type(' @Fo');

        self::assertStringNotContainsString('@Foo.php', $h->screen());
    }

    public function testAnEmailAddressOpensNothing(): void
    {
        $h = $this->connected();

        $h->type('write to me@Fo');

        self::assertStringNotContainsString('@Foo.php', $h->screen());
    }

    public function testAMentionTypedByHandIsResolvedAndASecretFileIsNot(): void
    {
        $h = $this->connected();

        $h->submit('compare @src/Bar.php and @.env');

        self::assertSame("Files mentioned: src/Bar.php\n\ncompare @src/Bar.php and @.env", $h->session->calls('startConversation')[0][0]);
    }

    public function testASecretFileIsNeverSuggested(): void
    {
        $h = $this->connected();

        $h->type('@.en');

        self::assertStringNotContainsString('@.env', $h->screen());
    }

    private function connected(): TuiHarness
    {
        $this->createWorkspace();
        mkdir($this->root.'/src');
        file_put_contents($this->root.'/Foo.php', '<?php');
        file_put_contents($this->root.'/src/Bar.php', '<?php');
        file_put_contents($this->root.'/.env', 'SECRET=1');

        return TuiHarness::boot($this->root)->connect();
    }
}

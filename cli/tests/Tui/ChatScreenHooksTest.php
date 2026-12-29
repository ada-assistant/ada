<?php

declare(strict_types=1);

namespace Ada\Cli\Tests\Tui;

use Ada\Cli\Sandbox\NoSandbox;
use Ada\Cli\Tests\Tool\WorkspaceFixtureTrait;
use PHPUnit\Framework\TestCase;

final class ChatScreenHooksTest extends TestCase
{
    use WorkspaceFixtureTrait;

    public function testTheWarningsOfTheStartSurviveTheConnection(): void
    {
        $this->createWorkspace();

        $h = TuiHarness::boot($this->root, withTools: true, readOnly: false, sandbox: new NoSandbox())->connect();

        self::assertStringContainsString('--no-sandbox: an approved shell command runs with your full privileges', str_replace("\n", ' ', $h->screen()));
    }

    public function testAProjectsHooksAreAnnouncedShownThenApproved(): void
    {
        $this->createWorkspace();
        $state = $this->root.'/.xdg-state';
        $previous = getenv('XDG_STATE_HOME');
        putenv('XDG_STATE_HOME='.$state);
        mkdir($this->root.'/.agents');
        file_put_contents($this->root.'/.agents/hooks.json', '{"after_tool":[{"tools":["fs_edit"],"run":"make format"}]}');

        try {
            $h = TuiHarness::boot($this->root)->connect();
            self::assertStringContainsString('hooks', $h->screen());
            self::assertStringContainsString('have not approved', $h->screen());

            $h->submit('/hooks');
            self::assertStringContainsString('make format', $h->screen());
            self::assertStringContainsString('not approved, they do not run', $h->screen());

            $h->submit('/hooks approve');
            self::assertStringContainsString('turns them off', $h->screen());

            $h->submit('/hooks revoke');
            self::assertStringContainsString('no longer run', $h->screen());
        } finally {
            false === $previous ? putenv('XDG_STATE_HOME') : putenv('XDG_STATE_HOME='.$previous);
        }
    }
}

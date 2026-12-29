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

    public function testAProjectsMcpServersAreAnnouncedShownThenApproved(): void
    {
        $this->createWorkspace();
        $previous = getenv('XDG_STATE_HOME');
        putenv('XDG_STATE_HOME='.$this->root.'/.xdg-state');
        mkdir($this->root.'/.agents');
        file_put_contents($this->root.'/.agents/mcp.json', '{"servers":{"db":{"command":"npx","args":["some-db-server"],"network":true}}}');

        try {
            $h = TuiHarness::boot($this->root, withTools: true, readOnly: false)->connect();
            self::assertStringContainsString('declares MCP servers', $h->screen());

            $h->submit('/mcp');
            self::assertStringContainsString('npx some-db-server (with network)', $h->screen());
            self::assertStringContainsString('not approved and not started', $h->screen());

            $h->submit('/mcp approve');
            self::assertStringContainsString('quit and come back', $h->screen());

            $h->submit('/mcp restart nope');
            self::assertStringContainsString('No server of that name', $h->screen());
        } finally {
            false === $previous ? putenv('XDG_STATE_HOME') : putenv('XDG_STATE_HOME='.$previous);
        }
    }

    public function testHooksAreNotApprovedBeforeTheyWereShownAndABrokenPersonalFileIsAnnounced(): void
    {
        $this->createWorkspace();
        $previous = ['XDG_STATE_HOME' => getenv('XDG_STATE_HOME'), 'XDG_CONFIG_HOME' => getenv('XDG_CONFIG_HOME')];
        putenv('XDG_STATE_HOME='.$this->root.'/.xdg-state');
        putenv('XDG_CONFIG_HOME='.$this->root.'/.xdg-config');
        mkdir($this->root.'/.xdg-config/ada', 0o700, true);
        file_put_contents($this->root.'/.xdg-config/ada/hooks.json', '{"before_tool":[{"run":"guard"}');
        mkdir($this->root.'/.agents');
        file_put_contents($this->root.'/.agents/hooks.json', '{"after_tool":[{"run":"make format"}]}');

        try {
            $h = TuiHarness::boot($this->root)->connect();
            self::assertStringContainsString('Your hooks', $h->screen());
            self::assertStringContainsString('are ignored', $h->screen());

            $h->submit('/hooks approve');
            self::assertStringContainsString('Not approved: read the hooks below', str_replace("\n", ' ', $h->screen()));
            self::assertStringContainsString('not approved, they do not run', $h->screen());

            $h->submit('/hooks approve');
            self::assertStringContainsString('approved as shown', $h->screen());
        } finally {
            foreach ($previous as $name => $value) {
                false === $value ? putenv($name) : putenv($name.'='.$value);
            }
        }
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

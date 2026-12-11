<?php

declare(strict_types=1);

namespace Ada\Cli\Tests\Tui;

use Ada\Cli\Policy\PermissionStore;
use Ada\Cli\Sandbox\NoSandbox;
use Ada\Cli\Tests\Tool\WorkspaceFixtureTrait;
use PHPUnit\Framework\TestCase;

final class ChatScreenPermissionsTest extends TestCase
{
    use WorkspaceFixtureTrait;

    public function testApprovingAllFileEditsAutoApprovesTheNextOneWithoutAPrompt(): void
    {
        $h = $this->connected();
        $h->submit('write');
        $h->emit($this->approval(1, 'fs_write', ['path' => 'a.txt', 'content' => 'a']));
        $h->down()->enter();

        $h->emit($this->approval(2, 'fs_write', ['path' => 'b.txt', 'content' => 'b']));

        self::assertSame([[1, true], [2, true]], array_map(static fn (array $call): array => [$call[0], $call[3]], $h->session->calls('decideApproval')));
        self::assertStringContainsString('auto-approved: all file edits', $h->screen());
        self::assertStringNotContainsString('Run this tool call once', $h->screen());
    }

    public function testApprovingAllMovesCoversTheNextBatchButNotAnOverwriteNorADeletion(): void
    {
        $h = $this->connected();
        $h->submit('tidy');
        $h->emit($this->approval(1, 'fs_move', ['moves' => [['from' => 'a.txt', 'into' => 'Docs']], 'create_dirs' => true]));

        self::assertStringContainsString('Approve all moves', $h->screen());
        self::assertStringContainsString('Those that overwrite nothing', $h->screen());
        $h->down()->enter();

        $h->emit($this->approval(2, 'fs_move', ['moves' => [['from' => 'b.txt', 'into' => 'Docs']]]));
        $h->emit($this->approval(3, 'fs_move', ['from' => 'c.txt', 'to' => 'd.txt', 'overwrite' => true]));

        self::assertSame([[1, true], [2, true]], array_map(static fn (array $call): array => [$call[0], $call[3]], $h->session->calls('decideApproval')));
        self::assertStringContainsString('auto-approved: all moves that overwrite nothing', $h->screen());
        self::assertStringNotContainsString('Approve all moves', substr($h->screen(), (int) strrpos($h->screen(), 'overwrite')));

        $h->down()->down()->enter();
        $h->emit($this->approval(4, 'fs_delete', ['path' => 'x']));
        self::assertCount(3, $h->session->calls('decideApproval'));
    }

    public function testAMoveThatOverwritesOffersNoSessionRule(): void
    {
        $h = $this->connected();
        $h->submit('tidy');
        $h->emit($this->approval(1, 'fs_move', ['from' => 'a.txt', 'to' => 'b.txt', 'overwrite' => true]));

        self::assertStringNotContainsString('Approve all moves', $h->screen());
    }

    public function testAShellCommandOffersItsPrefixAndTheRememberedRuleCoversTheNextCall(): void
    {
        $h = $this->connected();
        $h->submit('test');
        $h->emit($this->approval(1, 'shell_run', ['command' => 'npm test -- --watch=false']));

        self::assertStringContainsString('npm test …', $h->screen());
        $h->down()->enter();

        $h->emit($this->approval(2, 'shell_run', ['command' => 'npm test && npm test --silent']));
        $h->emit($this->approval(3, 'shell_run', ['command' => 'npm install']));

        $decisions = $h->session->calls('decideApproval');
        self::assertCount(2, $decisions);
        self::assertSame([2, true], [$decisions[1][0], $decisions[1][3]]);
        self::assertStringContainsString('Run this tool call once', $h->screen());
    }

    public function testARuleKeptForTheProjectSurvivesARestart(): void
    {
        $this->createWorkspace();
        $store = new PermissionStore($this->root.'/permissions.json');
        $h = $this->connected($store);
        $h->submit('test');
        $h->emit($this->approval(1, 'shell_run', ['command' => 'make check']));
        $h->down()->down()->enter();

        $second = $this->connected(new PermissionStore($this->root.'/permissions.json'));
        $second->submit('again');
        $second->emit($this->approval(5, 'shell_run', ['command' => 'make check']));

        self::assertSame([[5, true]], array_map(static fn (array $call): array => [$call[0], $call[3]], $second->session->calls('decideApproval')));
        self::assertSame(0o600, fileperms($this->root.'/permissions.json') & 0o777);
    }

    public function testAForbiddenCommandIsRefusedWithoutAskingTheHuman(): void
    {
        $h = $this->connected();
        $h->submit('x');
        $h->emit($this->approval(1, 'shell_run', ['command' => 'sudo rm -rf /var']));

        self::assertSame([[1, false]], array_map(static fn (array $call): array => [$call[0], $call[3]], $h->session->calls('decideApproval')));
        self::assertStringContainsString('refused locally', $h->screen());
    }

    public function testACommandWithARedirectionIsNeverCoveredByARule(): void
    {
        $h = $this->connected();
        $h->submit('x');
        $h->emit($this->approval(1, 'shell_run', ['command' => 'npm test']));
        $h->down()->enter();

        $h->emit($this->approval(2, 'shell_run', ['command' => 'npm test > /dev/null']));

        self::assertCount(1, $h->session->calls('decideApproval'));
        self::assertStringContainsString('Run this tool call once', $h->screen());
    }

    public function testPermissionsListsTheRulesAndRevokesTheOnePicked(): void
    {
        $h = $this->connected();
        $h->submit('/permissions');
        self::assertStringContainsString('No remembered permission', $h->screen());

        $h->submit('x');
        $h->emit($this->approval(1, 'shell_run', ['command' => 'make check']));
        $h->down()->enter();

        $h->submit('/permissions');
        self::assertStringContainsString('make check …', $h->screen());
        self::assertStringContainsString('this session', $h->screen());
        $h->enter();
        self::assertStringContainsString('Permission revoked', $h->screen());

        $h->emit($this->approval(2, 'shell_run', ['command' => 'make check']));
        self::assertStringContainsString('Run this tool call once', $h->screen());
    }

    private function connected(?PermissionStore $store = null): TuiHarness
    {
        if (!isset($this->root)) {
            $this->createWorkspace();
        }

        return TuiHarness::boot($this->root, withTools: true, readOnly: false, sandbox: new NoSandbox(), permissionStore: $store)->connect();
    }

    /**
     * @param array<string, mixed> $arguments
     *
     * @return array<string, mixed>
     */
    private function approval(int $id, string $tool, array $arguments): array
    {
        return ['type' => 'approval_request', 'id' => $id, 'tool_name' => 'device_laptop_'.$tool, 'tool_label' => $tool, 'arguments_summary' => '', 'arguments' => $arguments];
    }
}

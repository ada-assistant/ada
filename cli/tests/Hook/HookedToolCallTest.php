<?php

declare(strict_types=1);

namespace Ada\Cli\Tests\Hook;

use Ada\Cli\Hook\Hooks;
use Ada\Cli\Mcp\ConversationHandle;
use Ada\Cli\Mcp\ToolCallHandler;
use Ada\Cli\Mcp\ToolRegistry;
use Ada\Cli\Policy\ApprovalLedger;
use Ada\Cli\Policy\ApprovedFiles;
use Ada\Cli\Policy\AuditLog;
use Ada\Cli\Policy\CommandPolicy;
use Ada\Cli\Policy\DenyList;
use Ada\Cli\Policy\LocalPolicy;
use Ada\Cli\Policy\PathGuard;
use Ada\Cli\Policy\Workspace;
use Ada\Cli\Tests\Tool\WorkspaceFixtureTrait;
use Ada\Cli\Tool\FsWrite;
use Ada\Cli\Tool\Undo\TurnSnapshots;
use PHPUnit\Framework\TestCase;

final class HookedToolCallTest extends TestCase
{
    use WorkspaceFixtureTrait;

    private PathGuard $guard;
    private ApprovalLedger $ledger;
    private TurnSnapshots $snapshots;

    public function testAFileAHookReformattedIsStillUndone(): void
    {
        $handler = $this->handler(['after_tool' => [['tools' => ['fs_write'], 'run' => 'format']]], function (string $command, array $environment): array {
            file_put_contents($this->root.'/'.$environment['ADA_HOOK_PATH'], "formatted\n");

            return ['exit_code' => 0, 'output' => 'reformatted a.txt', 'timed_out' => false];
        });
        file_put_contents($this->root.'/a.txt', 'before');
        $arguments = ['path' => 'a.txt', 'content' => 'raw'];
        $this->ledger->record('conv-1', 'fs_write', $arguments, false);
        $this->snapshots->beginGroup();

        $result = $handler->handle('fs_write', $arguments);

        self::assertFalse($result->isError);
        self::assertStringContainsString('reformatted a.txt', (string) $result->note);
        self::assertSame("formatted\n", file_get_contents($this->root.'/a.txt'));

        $report = $this->snapshots->undoLastGroup($this->guard);

        self::assertSame([], $report->skipped);
        self::assertSame('before', file_get_contents($this->root.'/a.txt'));
    }

    public function testAHookThatObjectsStopsTheCallAndLeavesTheApprovalUnspent(): void
    {
        $codes = [1, 0];
        $handler = $this->handler(['before_tool' => [['run' => 'guard']]], static function () use (&$codes): array {
            return ['exit_code' => array_shift($codes), 'output' => 'not this file', 'timed_out' => false];
        });
        $arguments = ['path' => 'a.txt', 'content' => 'x'];
        $this->ledger->record('conv-1', 'fs_write', $arguments, false);

        $refused = $handler->handle('fs_write', $arguments);
        self::assertTrue($refused->isError);
        self::assertStringContainsString('not this file', $refused->text);
        self::assertFileDoesNotExist($this->root.'/a.txt');

        self::assertFalse($handler->handle('fs_write', $arguments)->isError, 'the approval given before the refusal still holds');
    }

    /**
     * @param array<string, mixed>                                                                                  $personal
     * @param \Closure(string, array<string, string>, int): array{exit_code: ?int, output: string, timed_out: bool} $run
     */
    private function handler(array $personal, \Closure $run): ToolCallHandler
    {
        $this->createWorkspace();
        $this->root = (string) realpath($this->root);
        $this->guard = new PathGuard(Workspace::open($this->root), new DenyList());
        $this->ledger = new ApprovalLedger();
        $this->snapshots = new TurnSnapshots();
        $state = $this->root.'/.state';
        mkdir($state);
        file_put_contents($state.'/hooks-personal.json', json_encode($personal));
        $conversation = new ConversationHandle();
        $conversation->set('conv-1');

        return new ToolCallHandler(
            new ToolRegistry([new FsWrite($this->guard)]),
            new LocalPolicy($this->ledger, new CommandPolicy()),
            new AuditLog($state.'/audit.jsonl'),
            $conversation,
            snapshots: $this->snapshots,
            hooks: new Hooks($this->guard, new ApprovedFiles($state.'/approved.json'), $state.'/hooks-personal.json', $run),
        );
    }
}

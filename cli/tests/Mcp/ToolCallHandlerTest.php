<?php

declare(strict_types=1);

namespace Ada\Cli\Tests\Mcp;

use Ada\Cli\Mcp\ConversationHandle;
use Ada\Cli\Mcp\ToolCallHandler;
use Ada\Cli\Mcp\ToolCallObserver;
use Ada\Cli\Mcp\ToolCallPhase;
use Ada\Cli\Mcp\ToolCallReport;
use Ada\Cli\Mcp\ToolRegistry;
use Ada\Cli\Policy\ApprovalLedger;
use Ada\Cli\Policy\AuditDecision;
use Ada\Cli\Policy\AuditLog;
use Ada\Cli\Policy\CommandPolicy;
use Ada\Cli\Policy\DenyList;
use Ada\Cli\Policy\LocalPolicy;
use Ada\Cli\Policy\PathGuard;
use Ada\Cli\Policy\Workspace;
use Ada\Cli\Tests\Tool\WorkspaceFixtureTrait;
use Ada\Cli\Tool\FsEdit;
use Ada\Cli\Tool\FsWrite;
use Ada\Cli\Tool\StreamingToolInterface;
use Ada\Cli\Tool\Undo\TurnSnapshots;
use PHPUnit\Framework\TestCase;

final class ToolCallHandlerTest extends TestCase
{
    use WorkspaceFixtureTrait;

    private string $auditPath;

    protected function setUp(): void
    {
        $this->auditPath = sys_get_temp_dir().'/ada-cli-audit-'.bin2hex(random_bytes(4)).'.jsonl';
    }

    protected function tearDown(): void
    {
        @unlink($this->auditPath);
    }

    public function testAReadOnlyToolExecutesDirectly(): void
    {
        $handler = $this->handler([new FakeTool('fs_read', readOnly: true)]);

        $result = $handler->handle('fs_read', ['path' => 'a.txt']);

        self::assertFalse($result->isError);
        self::assertStringContainsString('"ok":true', $result->text);
        self::assertAuditDecision(AuditDecision::Executed, $this->auditPath);
    }

    /**
     * The audit log records what actually happened — a path or a command — never a file's
     * content (fs_write's own "content" argument), even though it is right there in $arguments.
     */
    public function testRecordsTheResolvedPathAsTheAuditTargetNeverTheFileContent(): void
    {
        $ledger = new ApprovalLedger();
        $ledger->record('conv-1', 'fs_write', ['path' => 'a.txt', 'content' => 'SECRET-MARKER'], remember: false);

        $handler = $this->handler([new FakeTool('fs_write', readOnly: false)], $ledger);
        $handler->handle('fs_write', ['path' => 'a.txt', 'content' => 'SECRET-MARKER']);

        $lines = array_filter(explode(\PHP_EOL, (string) file_get_contents($this->auditPath)));
        $last = json_decode((string) end($lines), true);

        self::assertSame('a.txt', $last['target']);
        self::assertStringNotContainsString('SECRET-MARKER', (string) file_get_contents($this->auditPath));
    }

    public function testRecordsTheCommandAsTheAuditTargetForShellRun(): void
    {
        $ledger = new ApprovalLedger();
        $ledger->record('conv-1', 'shell_run', ['command' => 'ls -la'], remember: false);

        $handler = $this->handler([new FakeTool('shell_run', readOnly: false)], $ledger);
        $handler->handle('shell_run', ['command' => 'ls -la']);

        $lines = array_filter(explode(\PHP_EOL, (string) file_get_contents($this->auditPath)));
        $last = json_decode((string) end($lines), true);

        self::assertSame('ls -la', $last['target']);
    }

    public function testAWriteToolWithoutApprovalIsRefused(): void
    {
        $handler = $this->handler([new FakeTool('fs_write', readOnly: false)]);

        $result = $handler->handle('fs_write', ['path' => 'a.txt']);

        self::assertTrue($result->isError);
        self::assertStringContainsString('refused', $result->text);
        self::assertAuditDecision(AuditDecision::RefusedNoApproval, $this->auditPath);
    }

    public function testASubTaskNeverRunsAWriteEvenWithAnApprovalOnRecord(): void
    {
        $ledger = new ApprovalLedger();
        $ledger->record('conv-1', 'fs_write', ['path' => 'a.txt'], remember: false);
        $reports = [];
        $handler = $this->handler([new FakeTool('fs_write', readOnly: false)], $ledger, $this->observer($reports));

        $result = $handler->handle('fs_write', ['path' => 'a.txt'], inSubtask: true);

        self::assertTrue($result->isError);
        self::assertStringContainsString('delegated sub-task', $result->text);
        self::assertAuditDecision(AuditDecision::RefusedPolicy, $this->auditPath);
        self::assertSame([true, true], array_map(static fn (ToolCallReport $r): bool => $r->inSubtask, $reports));
    }

    public function testASubTaskCannotAskTheUserOrDriveTheirScreen(): void
    {
        $handler = $this->handler([new FakeTool('ask_user', readOnly: true), new FakeTool('todo_write', readOnly: true), new FakeTool('plan_propose', readOnly: true)]);

        foreach (['ask_user', 'todo_write', 'plan_propose'] as $name) {
            self::assertTrue($handler->handle($name, [], inSubtask: true)->isError, $name);
            self::assertFalse($handler->handle($name, [])->isError, $name);
        }
    }

    public function testASubTaskMayReadAndItsReportsAreMarked(): void
    {
        $reports = [];
        $handler = $this->handler([new FakeTool('fs_read', readOnly: true)], observer: $this->observer($reports));

        self::assertFalse($handler->handle('fs_read', ['path' => 'a.txt'], inSubtask: true)->isError);
        self::assertSame([true, true], array_map(static fn (ToolCallReport $r): bool => $r->inSubtask, $reports));
    }

    public function testAWriteToolWithApprovalExecutes(): void
    {
        $ledger = new ApprovalLedger();
        $ledger->record('conv-1', 'fs_write', ['path' => 'a.txt'], remember: false);

        $handler = $this->handler([new FakeTool('fs_write', readOnly: false)], $ledger);

        $result = $handler->handle('fs_write', ['path' => 'a.txt']);

        self::assertFalse($result->isError);
    }

    public function testAnUnknownToolIsAnError(): void
    {
        $handler = $this->handler([]);

        $result = $handler->handle('does_not_exist', []);

        self::assertTrue($result->isError);
        self::assertStringContainsString('Unknown tool', $result->text);
    }

    public function testAToolExceptionIsCaughtAndAudited(): void
    {
        $handler = $this->handler([new FakeTool('fs_read', readOnly: true)]);

        $result = $handler->handle('fs_read', ['fail' => true]);

        self::assertTrue($result->isError);
        self::assertSame('forced failure', $result->text);
        self::assertAuditDecision(AuditDecision::Error, $this->auditPath);
    }

    public function testAnUnexpectedThrowableIsAnsweredAndAuditedNotLeftToCrashTheTui(): void
    {
        $handler = $this->handler([new FakeTool('fs_read', readOnly: true, handler: static fn (): string => throw new \JsonException('boom'))]);

        $result = $handler->handle('fs_read', []);

        self::assertTrue($result->isError);
        self::assertStringContainsString('failed unexpectedly', $result->text);
        self::assertStringContainsString('boom', $result->text);
        self::assertAuditDecision(AuditDecision::Error, $this->auditPath);
    }

    /**
     * The public-tier guard applies even to a read-only tool, which otherwise skips LocalPolicy's
     * approval checks entirely — it is the one refusal that isn't about approval at all.
     */
    public function testAReadOnlyToolIsRefusedWhenTheConversationTierIsPublic(): void
    {
        $conversation = new ConversationHandle();
        $conversation->set('conv-1', isPublic: true);

        $handler = new ToolCallHandler(
            new ToolRegistry([new FakeTool('fs_read', readOnly: true)]),
            new LocalPolicy(new ApprovalLedger(), new CommandPolicy()),
            new AuditLog($this->auditPath),
            $conversation,
        );

        $result = $handler->handle('fs_read', ['path' => 'a.txt']);

        self::assertTrue($result->isError);
        self::assertStringContainsString('not private', $result->text);
        self::assertAuditDecision(AuditDecision::RefusedPolicy, $this->auditPath);
    }

    /**
     * @return array{ToolCallHandler, int}
     */
    private function handlerOnSession(\Closure $onRun): array
    {
        $conversation = new ConversationHandle();
        $conversation->set('conv-1');
        $handler = new ToolCallHandler(
            new ToolRegistry([new FakeTool('fs_read', readOnly: true, handler: static function () use ($onRun): string {
                $onRun();

                return '{"ok":true}';
            })]),
            new LocalPolicy(new ApprovalLedger(), new CommandPolicy()),
            new AuditLog($this->auditPath),
            $conversation,
            sessionId: 'aaaaaaaa-0000-4000-8000-000000000001',
        );

        return [$handler, 0];
    }

    public function testACallAddressedToAnotherSessionIsRefusedWithoutRunningAndAudited(): void
    {
        $ran = false;
        [$handler] = $this->handlerOnSession(static function () use (&$ran): void {
            $ran = true;
        });

        $result = $handler->handle('fs_read', ['path' => 'a.txt'], 'bbbbbbbb-0000-4000-8000-000000000002', 'conv-1');

        self::assertTrue($result->isError);
        self::assertFalse($ran);
        self::assertAuditDecision(AuditDecision::RefusedPolicy, $this->auditPath);
        $line = json_decode((string) file($this->auditPath)[0], true);
        self::assertSame('aaaaaaaa', $line['session']);
    }

    public function testACallAddressedToAnotherConversationIsRefusedWithoutRunning(): void
    {
        $ran = false;
        [$handler] = $this->handlerOnSession(static function () use (&$ran): void {
            $ran = true;
        });

        $result = $handler->handle('fs_read', ['path' => 'a.txt'], 'aaaaaaaa-0000-4000-8000-000000000001', 'conv-ELSEWHERE');

        self::assertTrue($result->isError);
        self::assertFalse($ran);
        self::assertAuditDecision(AuditDecision::RefusedPolicy, $this->auditPath);
    }

    public function testACallAddressedToThisSessionAndConversationRuns(): void
    {
        $ran = false;
        [$handler] = $this->handlerOnSession(static function () use (&$ran): void {
            $ran = true;
        });

        $result = $handler->handle('fs_read', ['path' => 'a.txt'], 'aaaaaaaa-0000-4000-8000-000000000001', 'conv-1');

        self::assertFalse($result->isError);
        self::assertTrue($ran);
    }

    public function testAnOlderServerSendingNoAddressStillRuns(): void
    {
        [$handler] = $this->handlerOnSession(static fn () => null);

        self::assertFalse($handler->handle('fs_read', ['path' => 'a.txt'])->isError);
    }

    public function testTheObserverSeesTheStartBeforeTheToolRunsAndTheOutcomeAfter(): void
    {
        $reports = [];
        $ranAfter = null;
        $tool = new FakeTool('fs_read', readOnly: true, handler: static function () use (&$reports, &$ranAfter): string {
            $ranAfter = \count($reports);

            return json_encode(['path' => 'a.txt', 'content' => 'a', 'total_lines' => 42], \JSON_THROW_ON_ERROR);
        });

        $this->handler([$tool], observer: $this->observer($reports))->handle('fs_read', ['path' => 'a.txt']);

        self::assertSame(1, $ranAfter, 'the start was reported before the tool ran');
        self::assertCount(2, $reports);
        self::assertSame(ToolCallPhase::Started, $reports[0]->phase);
        self::assertSame('a.txt', $reports[0]->target);
        self::assertSame(ToolCallPhase::Finished, $reports[1]->phase);
        self::assertSame(AuditDecision::Executed, $reports[1]->decision);
        self::assertFalse($reports[1]->isError);
        self::assertSame('42 lines', $reports[1]->summary);
        self::assertGreaterThanOrEqual(0.0, $reports[1]->durationMs);
    }

    public function testAStreamingToolReportsItsOutputBetweenTheStartAndTheEnd(): void
    {
        $reports = [];
        $tool = new class implements StreamingToolInterface {
            public function name(): string
            {
                return 'shell_run';
            }

            public function title(): string
            {
                return 'Run';
            }

            public function description(): string
            {
                return 'd';
            }

            public function readOnly(): bool
            {
                return true;
            }

            public function inputSchema(): array
            {
                return ['type' => 'object'];
            }

            public function call(array $arguments): string
            {
                return $this->callStreaming($arguments, static function (array $lines): void {
                });
            }

            public function callStreaming(array $arguments, \Closure $onOutput): string
            {
                $onOutput(['one']);
                $onOutput(['one', 'two']);

                return '{"exit_code":0}';
            }
        };

        $this->handler([$tool], observer: $this->observer($reports))->handle('shell_run', ['command' => 'make']);

        self::assertSame([ToolCallPhase::Started, ToolCallPhase::Progress, ToolCallPhase::Progress, ToolCallPhase::Finished], array_map(static fn (ToolCallReport $r): ToolCallPhase => $r->phase, $reports));
        self::assertSame(['one', 'two'], $reports[2]->output);
        self::assertSame('make', $reports[1]->target);
    }

    public function testTheObserverSeesARefusal(): void
    {
        $reports = [];

        $this->handler([new FakeTool('fs_write', readOnly: false)], observer: $this->observer($reports))->handle('fs_write', ['path' => 'a.txt', 'content' => 'x']);

        self::assertCount(2, $reports);
        self::assertTrue($reports[1]->isError);
        self::assertSame(AuditDecision::RefusedNoApproval, $reports[1]->decision);
        self::assertStringStartsWith('refused: ', $reports[1]->summary);
    }

    public function testTheObserverSeesAToolError(): void
    {
        $reports = [];

        $this->handler([new FakeTool('fs_read', readOnly: true)], observer: $this->observer($reports))->handle('fs_read', ['fail' => true]);

        self::assertSame(AuditDecision::Error, $reports[1]->decision);
        self::assertSame('error: forced failure', $reports[1]->summary);
    }

    public function testAWriteThatWentThroughReportsItsFilesAndLineCounts(): void
    {
        $reports = [];
        $ledger = new ApprovalLedger();
        $args = ['path' => 'a.txt', 'old_string' => 'x', 'new_string' => 'y'];
        $ledger->record('conv-1', 'fs_edit', $args, remember: false);
        $tool = new FakeTool('fs_edit', readOnly: false, handler: static fn (): string => json_encode(['replacements' => 1, 'added' => 4, 'removed' => 2], \JSON_THROW_ON_ERROR));

        $this->handler([$tool], $ledger, $this->observer($reports))->handle('fs_edit', $args);

        self::assertSame(['a.txt'], $reports[1]->files);
        self::assertSame(['added' => 4, 'removed' => 2], $reports[1]->changes);
        self::assertSame('1 replacement (+4 −2)', $reports[1]->summary);
    }

    public function testAWriteThatFailedReportsNoFiles(): void
    {
        $reports = [];
        $ledger = new ApprovalLedger();
        $ledger->record('conv-1', 'fs_write', ['path' => 'a.txt', 'fail' => true], remember: false);

        $this->handler([new FakeTool('fs_write', readOnly: false)], $ledger, $this->observer($reports))->handle('fs_write', ['path' => 'a.txt', 'fail' => true]);
        $this->handler([new FakeTool('fs_write', readOnly: false)], observer: $this->observer($reports))->handle('fs_write', ['path' => 'b.txt', 'content' => 'x']);

        self::assertSame([], $reports[1]->files);
        self::assertNull($reports[1]->changes);
        self::assertSame([], $reports[3]->files, 'a refusal changed nothing');
    }

    public function testAWriteIsSnapshottedOnlyWhenItWentThrough(): void
    {
        $this->createWorkspace();
        $root = $this->root;
        file_put_contents($root.'/a.txt', 'old');

        $guard = new PathGuard(Workspace::open($root), new DenyList());
        $snapshots = new TurnSnapshots();
        $ledger = new ApprovalLedger();
        $conversation = new ConversationHandle();
        $conversation->set('conv-1');
        $handler = new ToolCallHandler(new ToolRegistry([new FsWrite($guard), new FsEdit($guard)]), new LocalPolicy($ledger, new CommandPolicy()), new AuditLog($this->auditPath), $conversation, snapshots: $snapshots);

        $snapshots->beginGroup();
        $refused = ['path' => 'a.txt', 'content' => 'refused'];
        $handler->handle('fs_write', $refused);
        self::assertSame([], $snapshots->lastGroupFiles(), 'a refusal changes nothing');

        $failing = ['path' => 'a.txt', 'old_string' => 'absent', 'new_string' => 'x'];
        $ledger->record('conv-1', 'fs_edit', $failing, remember: false);
        self::assertTrue($handler->handle('fs_edit', $failing)->isError);
        self::assertSame([], $snapshots->lastGroupFiles(), 'a failed call changes nothing');

        $ok = ['path' => 'a.txt', 'content' => 'new'];
        $ledger->record('conv-1', 'fs_write', $ok, remember: false);
        self::assertFalse($handler->handle('fs_write', $ok)->isError);
        self::assertSame(['a.txt'], $snapshots->lastGroupFiles());

        $snapshots->undoLastGroup($guard);
        self::assertSame('old', file_get_contents($root.'/a.txt'));
    }

    public function testTheObserverNeverSeesFileContent(): void
    {
        $reports = [];
        $ledger = new ApprovalLedger();
        $ledger->record('conv-1', 'fs_write', ['path' => 'a.txt', 'content' => 'SECRET-MARKER'], remember: false);

        $this->handler([new FakeTool('fs_write', readOnly: false, handler: static fn (): string => json_encode(['bytes_written' => 13], \JSON_THROW_ON_ERROR))], $ledger, $this->observer($reports))
            ->handle('fs_write', ['path' => 'a.txt', 'content' => 'SECRET-MARKER']);

        self::assertStringNotContainsString('SECRET-MARKER', serialize($reports));
    }

    /**
     * @param list<ToolCallReport> $reports
     */
    private function observer(array &$reports): ToolCallObserver
    {
        $observer = new ToolCallObserver();
        $observer->setListener(static function (ToolCallReport $report) use (&$reports): void {
            $reports[] = $report;
        });

        return $observer;
    }

    /**
     * @param list<\Ada\Cli\Tool\LocalToolInterface> $tools
     */
    private function handler(array $tools, ?ApprovalLedger $ledger = null, ?ToolCallObserver $observer = null): ToolCallHandler
    {
        $conversation = new ConversationHandle();
        $conversation->set('conv-1');

        return new ToolCallHandler(
            new ToolRegistry($tools),
            new LocalPolicy($ledger ?? new ApprovalLedger(), new CommandPolicy()),
            new AuditLog($this->auditPath),
            $conversation,
            $observer ?? new ToolCallObserver(),
        );
    }

    private static function assertAuditDecision(AuditDecision $expected, string $path): void
    {
        $lines = array_filter(explode(\PHP_EOL, (string) file_get_contents($path)));
        $last = json_decode((string) end($lines), true);

        self::assertSame($expected->value, $last['decision']);
    }
}

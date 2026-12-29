<?php

declare(strict_types=1);

namespace Ada\Cli\Tests\Mcp;

use Ada\Cli\Mcp\ToolCallResult;
use Ada\Cli\Mcp\ToolCallSummary;
use Ada\Cli\Policy\AuditDecision;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ToolCallSummaryTest extends TestCase
{
    public function testDescribesTheCommandBeforeThePathAndNeverTheContent(): void
    {
        self::assertSame('ls -la', ToolCallSummary::describe(['command' => 'ls -la', 'path' => 'x']));
        self::assertSame('a.txt', ToolCallSummary::describe(['path' => 'a.txt', 'content' => 'SECRET']));
        self::assertSame('a.txt → b.txt', ToolCallSummary::describe(['from' => 'a.txt', 'to' => 'b.txt']));
        self::assertNull(ToolCallSummary::describe(['content' => 'SECRET']));
        self::assertSame('pr_comment #7', ToolCallSummary::describe(['operation' => 'pr_comment', 'number' => 7, 'body' => 'SECRET']));
        self::assertSame('job_log job 11', ToolCallSummary::describe(['operation' => 'job_log', 'job_id' => 11]));
        self::assertSame('push', ToolCallSummary::auditTarget(['operation' => 'push']));
        self::assertNull(ToolCallSummary::describe(['path' => ['not', 'a string']]));
    }

    /**
     * @param array<string, mixed> $output
     */
    #[DataProvider('outputs')]
    public function testSummarizesWhatEachToolReturned(string $tool, array $output, string $expected): void
    {
        $result = new ToolCallResult(json_encode($output, \JSON_THROW_ON_ERROR), isError: false);

        self::assertSame($expected, ToolCallSummary::summarize($tool, $result, AuditDecision::Executed));
    }

    /**
     * @return iterable<string, array{string, array<string, mixed>, string}>
     */
    public static function outputs(): iterable
    {
        yield 'a file' => ['fs_read', ['total_lines' => 42, 'content' => 'x'], '42 lines'];
        yield 'a one line file' => ['fs_read', ['total_lines' => 1], '1 line'];
        yield 'a directory' => ['fs_list', ['entries' => [1, 2, 3]], '3 entries'];
        yield 'an empty directory' => ['fs_list', ['entries' => []], '0 entries'];
        yield 'a search' => ['fs_search', ['results' => [1]], '1 match'];
        yield 'a glob' => ['fs_glob', ['files' => ['a.php', 'b.php']], '2 files'];
        yield 'questions asked' => ['ask_user', ['status' => 'asked', 'questions' => 2], '2 questions'];
        yield 'a plan proposed' => ['plan_propose', ['status' => 'proposed'], 'plan proposed'];
        yield 'tasks written' => ['todo_write', ['status' => 'updated', 'tasks' => 3], '3 tasks'];
        yield 'an edit' => ['fs_edit', ['replacements' => 3], '3 replacements'];
        yield 'a batch of moves' => ['fs_move', ['moved' => 212, 'created_dirs' => [], 'by_destination' => []], '212 moved'];
        yield 'a move' => ['fs_move', ['from' => 'a', 'to' => 'b', 'kind' => 'file'], 'moved'];
        yield 'an edit with its line counts' => ['fs_edit', ['replacements' => 2, 'added' => 12, 'removed' => 3], '2 replacements (+12 −3)'];
        yield 'a write with its line counts' => ['fs_write', ['bytes_written' => 13, 'added' => 1, 'removed' => 0], '13 bytes written (+1 −0)'];
        yield 'a trashed batch' => ['fs_delete', ['paths' => 3, 'deleted' => 5, 'trashed' => true], '5 sent to the Trash'];
        yield 'a delete' => ['fs_delete', ['path' => 'a', 'deleted' => 37], '37 deleted'];
        yield 'a write' => ['fs_write', ['bytes_written' => 13], '13 bytes written'];
        yield 'a command' => ['shell_run', ['exit_code' => 0, 'timed_out' => false], 'exit 0'];
        yield 'a read-only command' => ['shell_read', ['exit_code' => 1, 'timed_out' => false], 'exit 1'];
        yield 'a command that timed out' => ['shell_run', ['exit_code' => 124, 'timed_out' => true], 'exit 124 (timed out)'];
        yield 'pull requests' => ['forge_read', ['pull_requests' => [1, 2]], '2 pull requests'];
        yield 'checks' => ['forge_read', ['number' => 7, 'state' => 'failing', 'finished' => true, 'checks' => [1, 2, 3]], 'failing · 3 checks'];
        yield 'a job log' => ['forge_read', ['job_id' => 11, 'log' => 'boom'], '4 bytes'];
        yield 'a pull request opened' => ['forge_write', ['number' => 8, 'title' => 'T'], '#8'];
        yield 'a push' => ['forge_write', ['pushed' => 'feat/x', 'output' => ''], 'done'];
        yield 'an unknown tool' => ['device_x', ['a' => 1], '7 bytes'];
        yield 'a missing count' => ['fs_read', [], 'done'];
    }

    public function testABatchOfMovesIsShortForTheUiAndCompleteForTheAudit(): void
    {
        $arguments = ['moves' => [
            ['from' => 'a.pdf', 'into' => 'Docs'],
            ['from' => 'b.png', 'to' => 'Images/b.png'],
            ['from' => 'c.zip', 'into' => 'Archives/'],
            ['from' => 'd.zip', 'into' => 'Other'],
        ]];

        self::assertSame('4 moves → Docs, Images, +2', ToolCallSummary::describe($arguments));
        self::assertSame('a.pdf → Docs/a.pdf; b.png → Images/b.png; c.zip → Archives/c.zip; d.zip → Other/d.zip', ToolCallSummary::auditTarget($arguments));
        self::assertSame('a.txt → b.txt', ToolCallSummary::auditTarget(['from' => 'a.txt', 'to' => 'b.txt']));
        self::assertSame(['Docs', 'Images/b.png', 'Archives/', 'Other'], ToolCallSummary::files('fs_move', $arguments));
    }

    public function testABatchOfDeletionsIsCountedForTheUiAndListedForTheAudit(): void
    {
        $arguments = ['paths' => ['a.pdf', 'd/b.pdf']];

        self::assertSame('2 paths', ToolCallSummary::describe($arguments));
        self::assertSame('a.pdf; d/b.pdf', ToolCallSummary::auditTarget($arguments));
        self::assertSame(['a.pdf', 'd/b.pdf'], ToolCallSummary::files('fs_delete', $arguments));
    }

    public function testItNamesTheFilesAWriteToolChangedAndTheirLineCounts(): void
    {
        self::assertSame(['a.php'], ToolCallSummary::files('fs_edit', ['path' => 'a.php', 'old_string' => 'x']));
        self::assertSame(['a', 'b'], ToolCallSummary::files('fs_move', ['from' => 'a', 'to' => 'b']));
        self::assertSame(['d'], ToolCallSummary::files('fs_delete', ['path' => 'd']));
        self::assertSame([], ToolCallSummary::files('fs_read', ['path' => 'a.php']));
        self::assertSame([], ToolCallSummary::files('fs_write', ['path' => ['not', 'a string']]));

        self::assertSame(['added' => 3, 'removed' => 1], ToolCallSummary::changes('fs_write', '{"added":3,"removed":1}'));
        self::assertNull(ToolCallSummary::changes('fs_write', '{"bytes_written":3}'));
        self::assertNull(ToolCallSummary::changes('fs_move', '{"added":3,"removed":1}'));
        self::assertNull(ToolCallSummary::changes('fs_edit', 'not json'));
    }

    public function testNonJsonOutputIsCountedInBytes(): void
    {
        self::assertSame('5 bytes', ToolCallSummary::summarize('fs_read', new ToolCallResult('plain', false), AuditDecision::Executed));
    }

    public function testAnErrorShowsItsFirstLineOnlyAndTruncated(): void
    {
        $long = str_repeat('x', 200)."\nsecond line";

        $summary = ToolCallSummary::summarize('fs_read', new ToolCallResult($long, true), AuditDecision::Error);

        self::assertStringStartsWith('error: xxx', $summary);
        self::assertStringNotContainsString('second line', $summary);
        self::assertSame(80, mb_strlen(substr($summary, \strlen('error: '))));
        self::assertStringEndsWith('…', $summary);
    }

    public function testARefusalSaysSo(): void
    {
        self::assertSame('refused: denied', ToolCallSummary::summarize('shell_run', new ToolCallResult('denied', true), AuditDecision::RefusedPolicy));
        self::assertSame('refused: no approval', ToolCallSummary::summarize('fs_write', new ToolCallResult('no approval', true), AuditDecision::RefusedNoApproval));
    }

    public function testAnEditAcrossSeveralFilesNamesThemAll(): void
    {
        $arguments = ['files' => [['path' => 'a.php'], ['path' => 'src/b.php'], ['path' => 'c.php']]];

        self::assertSame('3 files: a.php, src/b.php, +1', ToolCallSummary::describe($arguments));
        self::assertSame(['a.php', 'src/b.php', 'c.php'], ToolCallSummary::files('fs_edit', $arguments));
        self::assertSame(['added' => 4, 'removed' => 2], ToolCallSummary::changes('fs_edit', (string) json_encode(['files_changed' => 3, 'replacements' => 5, 'added' => 4, 'removed' => 2])));
    }
}

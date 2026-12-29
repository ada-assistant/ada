<?php

declare(strict_types=1);

namespace Ada\Cli\Tests\Tool;

use Ada\Cli\Policy\DenyList;
use Ada\Cli\Policy\PathGuard;
use Ada\Cli\Policy\PathRefusedException;
use Ada\Cli\Policy\Workspace;
use Ada\Cli\Tool\FsEdit;
use Ada\Cli\Tool\ToolCallException;
use PHPUnit\Framework\TestCase;

final class FsEditTest extends TestCase
{
    use WorkspaceFixtureTrait;

    public function testReplacesTheExactTextAndReportsTheDiff(): void
    {
        $tool = $this->tool();
        file_put_contents($this->root.'/a.txt', "line1\nline2\nline3\n");

        $result = json_decode($tool->call(['path' => 'a.txt', 'old_string' => 'line2', 'new_string' => 'changed']), true);

        self::assertSame("line1\nchanged\nline3\n", file_get_contents($this->root.'/a.txt'));
        self::assertSame(1, $result['replacements']);
        self::assertStringContainsString('-line2', $result['diff']);
        self::assertStringContainsString('+changed', $result['diff']);
        self::assertCount(0, glob($this->root.'/.a.txt.ada-tmp-*') ?: [], 'No leftover temp file.');
    }

    public function testAnAmbiguousMatchIsRefusedWithItsCount(): void
    {
        $tool = $this->tool();
        file_put_contents($this->root.'/a.txt', "x\nx\n");

        try {
            $tool->call(['path' => 'a.txt', 'old_string' => 'x', 'new_string' => 'y']);
            self::fail('An ambiguous edit must be refused.');
        } catch (ToolCallException $e) {
            self::assertStringContainsString('2 times', $e->getMessage());
        }

        self::assertSame("x\nx\n", file_get_contents($this->root.'/a.txt'));
    }

    public function testReplaceAllChangesEveryOccurrence(): void
    {
        $tool = $this->tool();
        file_put_contents($this->root.'/a.txt', "x\nx\n");

        $result = json_decode($tool->call(['path' => 'a.txt', 'old_string' => 'x', 'new_string' => 'y', 'replace_all' => true]), true);

        self::assertSame("y\ny\n", file_get_contents($this->root.'/a.txt'));
        self::assertSame(2, $result['replacements']);
    }

    public function testTextThatIsNotThereIsRefused(): void
    {
        $tool = $this->tool();
        file_put_contents($this->root.'/a.txt', 'abc');

        $this->expectException(ToolCallException::class);
        $this->expectExceptionMessage('not found');
        $tool->call(['path' => 'a.txt', 'old_string' => 'zzz', 'new_string' => 'y']);
    }

    public function testAnEmptyOrUnchangedEditIsRefused(): void
    {
        $tool = $this->tool();
        file_put_contents($this->root.'/a.txt', 'abc');

        foreach ([['', 'y'], ['abc', 'abc']] as [$old, $new]) {
            try {
                $tool->call(['path' => 'a.txt', 'old_string' => $old, 'new_string' => $new]);
                self::fail('Expected a refusal.');
            } catch (ToolCallException) {
                self::assertSame('abc', file_get_contents($this->root.'/a.txt'));
            }
        }
    }

    public function testItNeverCreatesAFile(): void
    {
        $tool = $this->tool();

        $this->expectException(ToolCallException::class);
        $this->expectExceptionMessage('fs_write');
        $tool->call(['path' => 'missing.txt', 'old_string' => 'a', 'new_string' => 'b']);
    }

    public function testTheFileKeepsItsPermissions(): void
    {
        $tool = $this->tool();
        file_put_contents($this->root.'/run.sh', "#!/bin/sh\necho a\n");
        chmod($this->root.'/run.sh', 0755);

        $tool->call(['path' => 'run.sh', 'old_string' => 'echo a', 'new_string' => 'echo b']);

        self::assertSame(0755, fileperms($this->root.'/run.sh') & 0777);
    }

    public function testRefusesAPathOutsideTheRootAndASymlinkLeavingIt(): void
    {
        $tool = $this->tool();

        try {
            $tool->call(['path' => '../outside.txt', 'old_string' => 'a', 'new_string' => 'b']);
            self::fail('A path outside the root must be refused.');
        } catch (PathRefusedException) {
        }

        $outside = $this->root.'-outside.txt';
        file_put_contents($outside, 'abc');
        symlink($outside, $this->root.'/link.txt');

        try {
            $tool->call(['path' => 'link.txt', 'old_string' => 'abc', 'new_string' => 'x']);
            self::fail('A symlink leaving the root must be refused.');
        } catch (PathRefusedException) {
            self::assertSame('abc', file_get_contents($outside));
        } finally {
            unlink($outside);
        }
    }

    public function testSeveralEditsAreAppliedInOrderAndReportedTogether(): void
    {
        $tool = $this->tool();
        file_put_contents($this->root.'/a.txt', "one\ntwo\nthree\n");

        $result = json_decode($tool->call(['path' => 'a.txt', 'edits' => [
            ['old_string' => 'one', 'new_string' => 'uno'],
            ['old_string' => 'uno', 'new_string' => 'UNO'],
            ['old_string' => 'three', 'new_string' => 'tres'],
        ]]), true);

        self::assertSame("UNO\ntwo\ntres\n", file_get_contents($this->root.'/a.txt'));
        self::assertSame(3, $result['edits_applied']);
        self::assertSame(3, $result['replacements']);
        self::assertStringContainsString('+UNO', $result['diff']);
    }

    public function testAFailingEditWritesNothingAndNamesItself(): void
    {
        $tool = $this->tool();
        file_put_contents($this->root.'/a.txt', "one\ntwo\n");

        try {
            $tool->call(['path' => 'a.txt', 'edits' => [
                ['old_string' => 'one', 'new_string' => 'uno'],
                ['old_string' => 'missing', 'new_string' => 'x'],
            ]]);
            self::fail('Expected a ToolCallException.');
        } catch (ToolCallException $e) {
            self::assertStringContainsString('edit #2:', $e->getMessage());
            self::assertStringContainsString('after applying edits #1-1', $e->getMessage());
        }

        self::assertSame("one\ntwo\n", file_get_contents($this->root.'/a.txt'));
    }

    public function testReplaceAllAppliesPerEdit(): void
    {
        $tool = $this->tool();
        file_put_contents($this->root.'/a.txt', "x x\ny\n");

        $result = json_decode($tool->call(['path' => 'a.txt', 'edits' => [
            ['old_string' => 'x', 'new_string' => 'z', 'replace_all' => true],
            ['old_string' => 'y', 'new_string' => 'w'],
        ]]), true);

        self::assertSame("z z\nw\n", file_get_contents($this->root.'/a.txt'));
        self::assertSame(3, $result['replacements']);
    }

    public function testTheSingleFormAndTheListCannotBeMixed(): void
    {
        $tool = $this->tool();
        file_put_contents($this->root.'/a.txt', 'a');

        $this->expectException(ToolCallException::class);
        $this->expectExceptionMessage('not both');
        $tool->call(['path' => 'a.txt', 'old_string' => 'a', 'new_string' => 'b', 'edits' => [['old_string' => 'a', 'new_string' => 'b']]]);
    }

    public function testSomethingToChangeIsRequired(): void
    {
        $tool = $this->tool();
        file_put_contents($this->root.'/a.txt', 'a');

        $this->expectException(ToolCallException::class);
        $this->expectExceptionMessage('or pass "edits"');
        $tool->call(['path' => 'a.txt']);
    }

    public function testTheListIsBounded(): void
    {
        $tool = $this->tool();
        file_put_contents($this->root.'/a.txt', 'a');

        foreach ([[], array_fill(0, FsEdit::MAX_EDITS + 1, ['old_string' => 'a', 'new_string' => 'b'])] as $edits) {
            try {
                $tool->call(['path' => 'a.txt', 'edits' => $edits]);
                self::fail('Expected a ToolCallException.');
            } catch (ToolCallException) {
                self::assertSame('a', file_get_contents($this->root.'/a.txt'));
            }
        }
    }

    public function testTheToolIsNeverReadOnly(): void
    {
        self::assertFalse($this->tool()->readOnly());
    }

    public function testOneCallChangesSeveralFilesAndReportsEach(): void
    {
        $tool = $this->tool();
        file_put_contents($this->root.'/a.php', "<?php\nfunction total() {}\n");
        file_put_contents($this->root.'/b.php', "<?php\ntotal();\ntotal();\n");

        $result = json_decode($tool->call(['files' => [
            ['path' => 'a.php', 'old_string' => 'function total()', 'new_string' => 'function sum()'],
            ['path' => 'b.php', 'edits' => [['old_string' => 'total();', 'new_string' => 'sum();', 'replace_all' => true]]],
        ]]), true, flags: \JSON_THROW_ON_ERROR);

        self::assertSame("<?php\nfunction sum() {}\n", file_get_contents($this->root.'/a.php'));
        self::assertSame("<?php\nsum();\nsum();\n", file_get_contents($this->root.'/b.php'));
        self::assertSame([2, 3, 3, 3], [$result['files_changed'], $result['replacements'], $result['added'], $result['removed']]);
        self::assertSame(['a.php', 'b.php'], array_column($result['files'], 'path'));
        self::assertStringContainsString('+function sum()', $result['files'][0]['diff']);
    }

    public function testAnEditThatFailsInOneFileWritesNoneOfThem(): void
    {
        $tool = $this->tool();
        file_put_contents($this->root.'/a.php', 'one');
        file_put_contents($this->root.'/b.php', 'two');

        try {
            $tool->call(['files' => [
                ['path' => 'a.php', 'old_string' => 'one', 'new_string' => 'ONE'],
                ['path' => 'b.php', 'old_string' => 'missing', 'new_string' => 'x'],
            ]]);
            self::fail('The call should have been refused.');
        } catch (ToolCallException $e) {
            self::assertStringContainsString('"b.php": "old_string" was not found', $e->getMessage());
            self::assertStringContainsString('Nothing was written', $e->getMessage());
        }

        self::assertSame('one', file_get_contents($this->root.'/a.php'));
    }

    public function testAProtectedFileAmongSeveralRefusesTheWholeCall(): void
    {
        $tool = $this->tool();
        file_put_contents($this->root.'/a.php', 'one');
        file_put_contents($this->root.'/.env', 'SECRET=1');

        try {
            $tool->call(['files' => [['path' => 'a.php', 'old_string' => 'one', 'new_string' => 'ONE'], ['path' => '.env', 'old_string' => '1', 'new_string' => '2']]]);
            self::fail('The call should have been refused.');
        } catch (PathRefusedException) {
            self::assertSame('one', file_get_contents($this->root.'/a.php'));
        }
    }

    public function testAFileOfMixedLineEndingsIsEditedWhereItsLinesAreAsGiven(): void
    {
        $tool = $this->tool();
        file_put_contents($this->root.'/mixed.txt', "one\r\ntwo\r\nthree\nfour\n");

        $tool->call(['path' => 'mixed.txt', 'old_string' => "three\nfour", 'new_string' => "3\n4"]);
        self::assertSame("one\r\ntwo\r\n3\n4\n", file_get_contents($this->root.'/mixed.txt'));

        $tool->call(['path' => 'mixed.txt', 'old_string' => "one\ntwo", 'new_string' => "1\n2"]);
        self::assertSame("1\r\n2\r\n3\n4\n", file_get_contents($this->root.'/mixed.txt'));
    }

    public function testOneFileUnderTwoSpellingsIsRefusedBeforeAnythingIsWritten(): void
    {
        $tool = $this->tool();
        file_put_contents($this->root.'/a.php', 'one two');

        try {
            $tool->call(['files' => [
                ['path' => 'a.php', 'old_string' => 'one', 'new_string' => '1'],
                ['path' => './a.php', 'old_string' => 'two', 'new_string' => '2'],
            ]]);
            self::fail('The call should have been refused.');
        } catch (ToolCallException $e) {
            self::assertStringContainsString('listed twice', $e->getMessage());
            self::assertSame('one two', file_get_contents($this->root.'/a.php'));
        }
    }

    public function testTheSeveralFilesFormIsBoundedAndNeverMixed(): void
    {
        $edit = ['old_string' => 'a', 'new_string' => 'b'];

        foreach ([
            'pass nothing else beside it' => ['path' => 'a.php', 'files' => [['path' => 'b.php'] + $edit]],
            'is listed twice' => ['files' => [['path' => 'a.php'] + $edit, ['path' => 'a.php'] + $edit]],
            'needs a "path"' => ['files' => [$edit]],
            'At most 10 files' => ['files' => array_map(static fn (int $i): array => ['path' => "f{$i}.php"] + $edit, range(1, 11))],
            '"a.php": "old_string" and "new_string" are required' => ['files' => [['path' => 'a.php']]],
            'must be a non-empty list' => ['files' => []],
            '"path" is required' => $edit,
        ] as $message => $arguments) {
            try {
                FsEdit::filesFrom($arguments);
                self::fail('Expected a refusal: '.$message);
            } catch (ToolCallException $e) {
                self::assertStringContainsString($message, $e->getMessage());
            }
        }
    }

    public function testEveryFileOfTheCallCanBeUndone(): void
    {
        $tool = $this->tool();
        file_put_contents($this->root.'/a.php', 'one');
        file_put_contents($this->root.'/b.php', 'two');

        $entries = $tool->snapshot(['files' => [['path' => 'a.php', 'old_string' => 'one', 'new_string' => 'ONE'], ['path' => 'b.php', 'old_string' => 'two', 'new_string' => 'TWO']]]);

        self::assertSame([['a.php', 'one', 'ONE'], ['b.php', 'two', 'TWO']], array_map(static fn ($entry): array => [$entry->display, $entry->before, $entry->after], $entries));
    }

    private function tool(): FsEdit
    {
        $this->createWorkspace();

        return new FsEdit(new PathGuard(Workspace::open($this->root), new DenyList()));
    }

    public function testTextCopiedFromAReadMatchesAFileWithWindowsLineEndings(): void
    {
        $tool = $this->tool();
        file_put_contents($this->root.'/a.txt', "one\r\ntwo\r\nthree\r\n");

        $tool->call(['path' => 'a.txt', 'old_string' => "one\ntwo", 'new_string' => "1\n2\n2b"]);

        self::assertSame("1\r\n2\r\n2b\r\nthree\r\n", file_get_contents($this->root.'/a.txt'));
    }

    public function testATextThatIsNotThereSaysWhatToChange(): void
    {
        $before = "<?php\n\nfunction a()\n{\n    return 1;\n}\n";

        foreach ([
            "     5\t    return 1;" => 'without the number and the tab',
            "{\n  return 1;\n  }" => 'at lines 4-6, with other spaces or indentation',
            "function a()\n{\n    return 2;" => 'Its first line is at line 3',
            'nowhere' => 'Read the file again',
        ] as $old => $hint) {
            try {
                FsEdit::apply($before, $old, 'x', false);
                self::fail('The edit should have been refused.');
            } catch (ToolCallException $e) {
                self::assertStringContainsString($hint, $e->getMessage());
            }
        }
    }
}

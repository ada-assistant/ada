<?php

declare(strict_types=1);

namespace Ada\Cli\Tests\Tui;

use Ada\Cli\Tui\Input\InputHistory;
use PHPUnit\Framework\TestCase;

final class InputHistoryTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir().'/ada-cli-history-'.bin2hex(random_bytes(4));
    }

    protected function tearDown(): void
    {
        foreach (glob($this->dir.'/*') ?: [] as $file) {
            @unlink($file);
        }
        @rmdir($this->dir);
    }

    public function testPreviousWalksBackAndNextWalksForwardEndingOnTheDraft(): void
    {
        $history = new InputHistory(null);
        $history->push('first');
        $history->push('second');

        self::assertSame('second', $history->previous('dra'));
        self::assertSame('first', $history->previous('ignored'));
        self::assertSame('first', $history->previous('ignored'), 'stays on the oldest');
        self::assertSame('second', $history->next());
        self::assertSame('dra', $history->next());
        self::assertFalse($history->isBrowsing());
        self::assertNull($history->next());
    }

    public function testNothingToRecallWhenEmpty(): void
    {
        self::assertNull((new InputHistory(null))->previous(''));
    }

    public function testBlankAndConsecutiveDuplicateEntriesAreIgnored(): void
    {
        $history = new InputHistory(null);
        $history->push('same');
        $history->push('same');
        $history->push('   ');
        $history->push('');
        $history->push('other');
        $history->push('same');

        self::assertSame('same', $history->previous(''));
        self::assertSame('other', $history->previous(''));
        self::assertSame('same', $history->previous(''));
        self::assertSame('same', $history->previous(''), 'only three entries');
    }

    public function testPushingStopsBrowsing(): void
    {
        $history = new InputHistory(null);
        $history->push('a');
        $history->previous('draft');

        $history->push('b');

        self::assertFalse($history->isBrowsing());
        self::assertSame('b', $history->previous(''));
    }

    public function testIsKeptAcrossInstancesInTheFile(): void
    {
        $path = $this->dir.'/history';
        $first = new InputHistory($path);
        $first->push('hello');
        $first->push("multi\nline with \"quotes\" and é");

        $second = new InputHistory($path);

        self::assertSame("multi\nline with \"quotes\" and é", $second->previous(''));
        self::assertSame('hello', $second->previous(''));
    }

    public function testTheFileIsPrivate(): void
    {
        $path = $this->dir.'/state/history';
        (new InputHistory($path))->push('secret-ish');

        self::assertSame('0600', substr(\sprintf('%o', fileperms($path)), -4));
        self::assertSame('0700', substr(\sprintf('%o', fileperms(\dirname($path))), -4));
        @unlink($path);
        @rmdir(\dirname($path));
    }

    public function testKeepsOnlyTheLatestEntriesInMemoryAndInTheFile(): void
    {
        $path = $this->dir.'/history';
        $history = new InputHistory($path, max: 3);
        foreach (['a', 'b', 'c', 'd', 'e'] as $entry) {
            $history->push($entry);
        }

        self::assertSame('e', $history->previous(''));
        self::assertSame('d', $history->previous(''));
        self::assertSame('c', $history->previous(''));
        self::assertSame('c', $history->previous(''));

        self::assertSame(['c', 'd', 'e'], array_map(static fn (string $line): string => json_decode($line, true), file($path, \FILE_IGNORE_NEW_LINES) ?: []));

        $smaller = new InputHistory($path, max: 2);
        self::assertSame('e', $smaller->previous(''));
        self::assertSame('d', $smaller->previous(''));
        self::assertSame('d', $smaller->previous(''), 'a smaller max on load keeps the newest');
    }

    public function testCorruptLinesAreSkipped(): void
    {
        mkdir($this->dir);
        file_put_contents($this->dir.'/history', "\"good\"\nnot json\n{\"a\":1}\n\n\"also good\"\n");

        $history = new InputHistory($this->dir.'/history');

        self::assertSame('also good', $history->previous(''));
        self::assertSame('good', $history->previous(''));
        self::assertSame('good', $history->previous(''));
    }

    public function testAnUnwritablePathNeverBreaksTheChat(): void
    {
        $blocker = $this->dir.'-blocker';
        file_put_contents($blocker, 'a file where a directory should be');

        try {
            $history = new InputHistory($blocker.'/history');
            $history->push('still works in memory');

            self::assertSame('still works in memory', $history->previous(''));
        } finally {
            @unlink($blocker);
        }
    }

    public function testTrimmingKeepsTheEntriesAnotherInstanceAppended(): void
    {
        mkdir($this->dir);
        $path = $this->dir.'/history';
        $first = new InputHistory($path, 3);
        $second = new InputHistory($path, 3);

        $first->push('a');
        $first->push('b');
        $second->push('from-other');
        $first->push('c');
        $first->push('d');

        $reloaded = new InputHistory($path, 3);
        self::assertSame('d', $reloaded->previous(''));
        self::assertSame('c', $reloaded->previous(''));
        self::assertSame('from-other', $reloaded->previous(''));
    }

    public function testAllListsTheNewestFirstWithoutDuplicates(): void
    {
        $history = new InputHistory(null);
        foreach (['one', 'two', 'one', 'three'] as $entry) {
            $history->push($entry);
        }

        self::assertSame(['three', 'one', 'two'], $history->all());
        self::assertSame([], (new InputHistory(null))->all());
    }
}

<?php

declare(strict_types=1);

namespace Ada\Cli\Tests\Tui;

use Ada\Cli\Tests\Tool\WorkspaceFixtureTrait;
use Ada\Cli\Tool\Undo\UndoEntry;
use Ada\Cli\Tool\Undo\UndoKind;
use PHPUnit\Framework\TestCase;

final class ChatScreenSlashTest extends TestCase
{
    use WorkspaceFixtureTrait;

    public function testTypingASlashListsTheCommandsAndTabFillsTheSelectedOne(): void
    {
        $h = $this->connected();

        $h->type('/lo');
        self::assertStringContainsString('connect (or reconnect) this device', $h->screen());

        $h->type("\t");

        self::assertStringContainsString('/login ', $h->screen());
        self::assertStringNotContainsString('connect (or reconnect) this device', $h->screen());
    }

    public function testEnterOnASuggestionRunsTheCommand(): void
    {
        $h = $this->connected();

        $h->type('/hel')->enter();

        self::assertStringContainsString('Commands', $h->screen());
        self::assertSame([], $h->session->calls('startConversation'));
    }

    public function testAnUnknownCommandIsReportedAndNeverSentAsAMessage(): void
    {
        $h = $this->connected();

        $h->submit('/frobnicate');

        self::assertStringContainsString('Unknown command: /frobnicate', $h->screen());
        self::assertSame([], $h->session->calls('startConversation'));
    }

    public function testNewStartsOverAndLogoutDisconnects(): void
    {
        $h = $this->connected();
        $h->submit('hi');
        $h->emit(['type' => 'turn_complete']);

        $h->submit('/new');
        self::assertStringContainsString('Started a new conversation', $h->screen());
        self::assertStringNotContainsString('│ hi', $h->screen());

        $h->submit('/logout');
        self::assertCount(1, $h->session->calls('endSession'));
        self::assertStringContainsString('Not connected', $h->screen());
    }

    public function testDiffShowsTheChangesAndSaysUntrackedFilesAreLeftOut(): void
    {
        $h = $this->connectedWithGit(static fn (array $argv): string => match (true) {
            \in_array('--name-only', $argv, true) => "src/A.php\0",
            \in_array('--stat', $argv, true) => " src/A.php | 2 +-\n",
            default => "-old line\n+new line",
        });

        $h->submit('/diff');

        self::assertStringContainsString('src/A.php | 2 +-', $h->screen());
        self::assertStringContainsString('+new line', $h->screen());
        self::assertStringContainsString('Untracked files are not shown', $h->screen());
    }

    public function testDiffAdaOnlyShowsWhatAdaChanged(): void
    {
        $seen = [];
        $h = $this->connectedWithGit(static function (array $argv) use (&$seen): string {
            $separator = array_search('--', $argv, true);
            if (false !== $separator) {
                $seen = \array_slice($argv, $separator + 1);
            }

            return \in_array('--name-only', $argv, true) ? "mine.php\0theirs.php\0" : "-a\n+b";
        });
        $h->submit('refactor');
        $h->session->emitToolCall('fs_edit', ['path' => 'mine.php'], json_encode(['replacements' => 1, 'added' => 1, 'removed' => 1], \JSON_THROW_ON_ERROR));
        $h->tick(3);
        $h->emit(['type' => 'turn_complete']);

        $h->submit('/diff ada');

        self::assertSame(['mine.php'], $seen);
    }

    public function testDiffWithoutChangesOrWithoutGitSaysSo(): void
    {
        $clean = $this->connectedWithGit(static fn (array $argv): string => '');
        $clean->submit('/diff --staged');
        self::assertStringContainsString('No staged changes', $clean->screen());

        $noGit = $this->connectedWithGit(static fn (array $argv): ?string => null);
        $noGit->submit('/diff');
        self::assertStringContainsString('not a git repository', $noGit->screen());
    }

    public function testDiffRefusesAnUnknownArgumentAndAnOngoingTurn(): void
    {
        $calls = 0;
        $h = $this->connectedWithGit(static function (array $argv) use (&$calls): string {
            ++$calls;

            return '';
        });

        $h->submit('/diff nonsense');
        self::assertStringContainsString('Usage: /diff [ada] [--staged]', $h->screen());

        $h->submit('hello');
        $h->submit('/diff');

        self::assertStringContainsString('Cannot show the diff while a prompt or a turn is in progress', $h->screen());
        self::assertSame(0, $calls);
    }

    public function testUndoRevertsTheLastChangesAfterAConfirmationAndTellsTheModelOnTheNextMessage(): void
    {
        $h = $this->connected();
        file_put_contents($this->root.'/a.txt', 'new');
        $h->submit('change a');
        $h->runtime->snapshots->stage([new UndoEntry(UndoKind::Write, 'a.txt', 'old', 'new')]);
        $h->runtime->snapshots->commit();
        $h->emit(['type' => 'turn_complete']);

        $h->submit('/undo');
        self::assertStringContainsString("Revert ada's last changes (a.txt)?", $h->screen());
        self::assertSame('new', file_get_contents($this->root.'/a.txt'), 'nothing happens before the confirmation');

        $h->enter();

        self::assertSame('old', file_get_contents($this->root.'/a.txt'));
        self::assertStringContainsString('Reverted 1 file: a.txt', $h->screen());

        $h->submit('thanks');
        $sent = $h->session->calls('sendMessage');
        self::assertStringStartsWith('Note: the user reverted your previous edits to a.txt', $sent[0][0]);
        self::assertStringEndsWith("\n\nthanks", $sent[0][0]);
        self::assertStringNotContainsString('Note: the user reverted', $h->screen());

        $h->emit(['type' => 'turn_complete']);
        $h->submit('and again');
        self::assertSame('and again', $h->session->calls('sendMessage')[1][0], 'the note is told once');
    }

    public function testUndoCanBeCancelledAndSaysWhenThereIsNothingToUndo(): void
    {
        $h = $this->connected();
        $h->submit('/undo');
        self::assertStringContainsString('Nothing to undo', $h->screen());

        file_put_contents($this->root.'/a.txt', 'new');
        $h->submit('change a');
        $h->runtime->snapshots->stage([new UndoEntry(UndoKind::Write, 'a.txt', 'old', 'new')]);
        $h->runtime->snapshots->commit();
        $h->emit(['type' => 'turn_complete']);

        $h->submit('/undo');
        $h->esc();

        self::assertSame('new', file_get_contents($this->root.'/a.txt'));
        self::assertStringNotContainsString('Reverted', $h->screen());
    }

    public function testUndoSaysWhatItCouldNotRestoreAndSendsNoNoteForIt(): void
    {
        $h = $this->connected();
        file_put_contents($this->root.'/a.txt', 'edited since');
        $h->submit('change a');
        $h->runtime->snapshots->stage([new UndoEntry(UndoKind::Write, 'a.txt', 'old', 'new')]);
        $h->runtime->snapshots->commit();
        $h->emit(['type' => 'turn_complete']);

        $h->submit('/undo');
        $h->enter();
        $h->submit('ok');

        self::assertStringContainsString('a.txt not restored: changed since', $h->screen());
        self::assertSame('edited since', file_get_contents($this->root.'/a.txt'));
        self::assertSame('ok', $h->session->calls('sendMessage')[0][0]);
    }

    public function testUndoIsRefusedWhileATurnRuns(): void
    {
        $h = $this->connected();
        file_put_contents($this->root.'/a.txt', 'new');
        $h->submit('change a');
        $h->runtime->snapshots->stage([new UndoEntry(UndoKind::Write, 'a.txt', 'old', 'new')]);
        $h->runtime->snapshots->commit();

        $h->submit('/undo');

        self::assertStringContainsString('Cannot undo while a prompt or a turn is in progress', $h->screen());
        self::assertSame('new', file_get_contents($this->root.'/a.txt'));
    }

    private function connectedWithGit(\Closure $git): TuiHarness
    {
        $this->createWorkspace();

        return TuiHarness::boot($this->root, git: $git)->connect();
    }

    private function connected(): TuiHarness
    {
        $this->createWorkspace();

        return TuiHarness::boot($this->root)->connect();
    }
}

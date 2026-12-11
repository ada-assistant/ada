<?php

declare(strict_types=1);

namespace Ada\Cli\Tui\Shell;

use Ada\Cli\Tui\TerminalText;
use Ada\Cli\Tui\Transcript\Transcript;

/**
 * `!command` in the chat: runs it, shows what it printed, and keeps both for the next message — the
 * model then reads what the person just did. A command alone never starts a turn.
 */
final class ShellPassthroughController
{
    // what rides along with the next message, all commands together
    public const int MAX_NOTE_CHARS = 16_000;

    /** @var list<string> */
    private array $notes = [];

    /**
     * @param \Closure(): bool $isBusy
     * @param \Closure(): void $paint  draws the screen now: the command blocks the loop until it ends
     */
    public function __construct(
        private readonly ?ShellPassthrough $shell,
        private readonly Transcript $transcript,
        private readonly \Closure $isBusy,
        private readonly \Closure $paint,
    ) {
    }

    public static function matches(string $line): bool
    {
        return str_starts_with($line, '!') && '' !== trim(ltrim($line, '!'));
    }

    /**
     * @return bool false when the line could not be taken now and is handed back as a draft
     */
    public function handle(string $line): bool
    {
        // "!!" opens the network for this one command
        $network = str_starts_with($line, '!!');
        $command = trim(substr($line, $network ? 2 : 1));

        if (null === $this->shell) {
            $this->transcript->addError('✗ No shell here: no OS sandbox is available on this machine (see /doctor).');

            return true;
        }

        if (($this->isBusy)()) {
            $this->transcript->addError('✗ Not now: wait for the turn to end, or answer what is asked.');

            return false;
        }

        $this->transcript->addSystem(self::block('$ '.$command));
        ($this->paint)();

        $outcome = $this->shell->run($command, $network);
        if (null !== $outcome->refusal) {
            $this->transcript->addError('✗ '.$outcome->refusal);

            return true;
        }

        $status = match (true) {
            $outcome->timedOut => 'timed out',
            0 !== $outcome->exitCode => \sprintf('exit %d', $outcome->exitCode ?? -1),
            default => null,
        };
        $shown = ('' === $outcome->output ? '(no output)' : $outcome->output).(null === $status ? '' : "\n[".$status.']').($outcome->truncated ? "\n[output truncated]" : '');
        $this->transcript->addSystem(self::block($shown));
        $this->notes[] = '$ '.$command."\n".$shown;

        return true;
    }

    /**
     * What goes at the head of the next message, once.
     */
    public function takeNote(): ?string
    {
        if ([] === $this->notes) {
            return null;
        }

        $note = "Commands I ran myself in this terminal, with their output:\n\n".implode("\n\n", $this->notes);
        $this->notes = [];

        // the tail is where a failing command says why
        return \strlen($note) <= self::MAX_NOTE_CHARS ? $note : mb_strcut($note, 0, 400)."\n… (cut)\n".mb_strcut($note, \strlen($note) - self::MAX_NOTE_CHARS + 420);
    }

    public function hasNote(): bool
    {
        return [] !== $this->notes;
    }

    public function forget(): void
    {
        $this->notes = [];
    }

    // a fenced block whatever the output holds: a run of backticks in it cannot close the fence
    public static function block(string $text): string
    {
        return "````\n".str_replace('````', "`\u{200b}`\u{200b}`\u{200b}`", TerminalText::sanitize($text))."\n````";
    }
}

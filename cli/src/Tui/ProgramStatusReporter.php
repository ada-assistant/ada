<?php

declare(strict_types=1);

namespace Ada\Cli\Tui;

use Ada\Cli\Config\Settings;
use Symfony\Component\Tui\Terminal\ProgramStatus\ProgramBlockKind;
use Symfony\Component\Tui\Terminal\ProgramStatus\ProgramState;
use Symfony\Component\Tui\Terminal\ProgramStatus\ProgramStatus;
use Symfony\Component\Tui\Terminal\TerminalInterface;

/**
 * Tells the terminal what this ada is doing (OSC 7501), so a multiplexer or a tab bar can show
 * which session works, which one waits for its user and which one is done. A terminal that does
 * not know the sequence ignores it. The texts are fixed: nothing the model or the server wrote
 * ever leaves the window this way.
 */
final class ProgramStatusReporter
{
    private const string APP = 'ada';

    private ?ProgramState $state = null;
    private ?ProgramBlockKind $kind = null;
    private bool $shown = false;

    public function __construct(
        private readonly TerminalInterface $terminal,
        private readonly Settings $settings,
    ) {
    }

    /**
     * Called whenever the screen may have moved on; writes only when the state changed.
     */
    public function report(bool $turnInFlight, ?ProgramBlockKind $blockedOn, bool $turnFailed): void
    {
        $state = match (true) {
            null !== $blockedOn => ProgramState::Blocked,
            $turnInFlight => ProgramState::Working,
            ProgramState::Working === $this->state, ProgramState::Blocked === $this->state => $turnFailed ? ProgramState::Error : ProgramState::Done,
            default => $this->state,
        };

        if ('off' === $this->settings->notifications()) {
            $this->state = $state;
            $this->kind = $blockedOn;
            $this->clear();

            return;
        }

        if (null === $state || ($this->shown && $state === $this->state && $blockedOn === $this->kind)) {
            return;
        }

        $this->state = $state;
        $this->kind = $blockedOn;
        $this->shown = true;
        $this->terminal->setProgramStatus(new ProgramStatus($state, self::message($state, $blockedOn), self::APP, $blockedOn));
    }

    public function clear(): void
    {
        if ($this->shown) {
            $this->shown = false;
            $this->terminal->clearProgramStatus();
        }
    }

    private static function message(ProgramState $state, ?ProgramBlockKind $kind): ?string
    {
        return match ($state) {
            ProgramState::Working => 'Generating',
            ProgramState::Blocked => ProgramBlockKind::Question === $kind ? 'Waiting for your answer' : 'Waiting for your approval',
            ProgramState::Done => 'Ready',
            ProgramState::Error => 'Turn failed',
            ProgramState::Idle => null,
        };
    }
}

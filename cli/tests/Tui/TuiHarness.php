<?php

declare(strict_types=1);

namespace Ada\Cli\Tests\Tui;

use Ada\Cli\Auth\Credentials;
use Ada\Cli\Auth\CredentialsResolver;
use Ada\Cli\Auth\CredentialStore;
use Ada\Cli\Config\Settings;
use Ada\Cli\Config\SettingsStore;
use Ada\Cli\Diagnostics\Doctor;
use Ada\Cli\Policy\PermissionStore;
use Ada\Cli\Sandbox\Sandbox;
use Ada\Cli\Session\ChatSessionFactory;
use Ada\Cli\Session\ToolRuntime;
use Ada\Cli\Tests\Session\FakeChatSession;
use Ada\Cli\Tests\Support\FrozenClock;
use Ada\Cli\Tui\ChatScreen;
use Ada\Cli\Tui\Input\InputHistory;
use Ada\Cli\Tui\Keymap;
use Ada\Cli\Tui\Slash\CustomCommands;
use Symfony\Component\Tui\Terminal\VirtualTerminal;
use Symfony\Component\Tui\Tui;

/**
 * Drives a ChatScreen the way a person would — keys in, screen out — on a virtual terminal, a fake
 * session and a frozen clock. Time only moves through tick(), so nothing here sleeps.
 */
final class TuiHarness
{
    private function __construct(
        public readonly ChatScreen $screen,
        public readonly Tui $tui,
        public readonly VirtualTerminal $terminal,
        public readonly FakeChatSession $session,
        public readonly FrozenClock $clock,
        public readonly CredentialStore $credentialStore,
        private readonly string $root,
        public readonly ToolRuntime $runtime,
    ) {
    }

    public static function boot(string $root, int $cols = 100, int $rows = 40, ?InputHistory $history = null, bool $withTools = false, bool $readOnly = true, ?Sandbox $sandbox = null, ?PermissionStore $permissionStore = null, ?\Closure $git = null, ?\Closure $legacyGuard = null, ?string $userCommandsDir = null, ?Settings $settings = null): self
    {
        $terminal = new VirtualTerminal($cols, $rows);
        $keybindings = Keymap::sharedKeybindings();
        $tui = new Tui(terminal: $terminal, keybindings: $keybindings);
        $clock = new FrozenClock();
        $session = new FakeChatSession();
        $credentialStore = new CredentialStore(pathOverride: $root.'/credentials.json');

        $runtime = ChatSessionFactory::prepare($root, allowHome: false, readOnly: $readOnly, withTools: $withTools, settings: $settings, sandbox: $sandbox, permissionStore: $permissionStore ?? new PermissionStore(null));
        $screen = new ChatScreen($tui, $keybindings, $runtime, static fn (): FakeChatSession => $session, $credentialStore, new SettingsStore(pathOverride: $root.'/config.json'), new Doctor(new CredentialsResolver($credentialStore)), clock: $clock, history: $history ?? new InputHistory(null), gitRunner: $git, legacyInstanceGuard: $legacyGuard, customCommands: new CustomCommands($runtime->pathGuard, $userCommandsDir));
        $screen->boot();
        $tui->start();

        return new self($screen, $tui, $terminal, $session, $clock, $credentialStore, $root, $runtime);
    }

    public function connect(string $server = 'https://ada.example.test'): self
    {
        $this->screen->connectSession(new Credentials($server, 'device-public-id', 'test-device', 'ada_test-token'));
        $this->tick();

        return $this;
    }

    public function type(string $text): self
    {
        $this->tui->handleInput($text);

        return $this;
    }

    public function tab(): self
    {
        return $this->type("\t");
    }

    public function enter(): self
    {
        return $this->type("\r");
    }

    public function submit(string $line): self
    {
        return $this->type($line)->enter();
    }

    public function esc(): self
    {
        return $this->type("\x1b");
    }

    public function ctrlC(): self
    {
        return $this->type("\x03");
    }

    public function ctrlO(): self
    {
        return $this->type("\x0f");
    }

    public function ctrlD(): self
    {
        return $this->type("\x04");
    }

    public function ctrlL(): self
    {
        return $this->type("\x0c");
    }

    public function up(): self
    {
        return $this->type("\x1b[A");
    }

    public function down(): self
    {
        return $this->type("\x1b[B");
    }

    public function left(): self
    {
        return $this->type("\x1b[D");
    }

    public function right(): self
    {
        return $this->type("\x1b[C");
    }

    // xterm modifyOtherKeys encoding: the virtual terminal is not Kitty-capable
    public function shiftEnter(): self
    {
        return $this->type("\x1b[27;2;13~");
    }

    /**
     * @param array<string, mixed> $event
     */
    public function emit(array $event): self
    {
        $this->session->emit($event);

        return $this->tick();
    }

    public function tick(int $times = 1, float $advanceSeconds = 0.0): self
    {
        for ($i = 0; $i < $times; ++$i) {
            $this->clock->advance($advanceSeconds);
            $this->tui->tick();
        }

        return $this;
    }

    /**
     * A forced render bypasses the ScreenWriter's line-diffing, so the assertion sees the whole
     * screen, not just what changed since the previous call.
     *
     * @phpstan-impure
     */
    public function screen(): string
    {
        return preg_replace('/\s+/', ' ', implode("\n", $this->lines())) ?? '';
    }

    /**
     * @return list<string>
     */
    public function lines(): array
    {
        // frames drawn by earlier ticks are still pending in the terminal: drop them, or a
        // "not on screen" assertion would be answered by a frame that is long gone
        $this->terminal->consumeOutput();
        $this->tui->requestRender(force: true);
        $this->tui->processRender();

        return preg_split('/\r?\n/', $this->drain()) ?: [];
    }

    /**
     * Whatever was written to the terminal since the last read, ANSI removed — without asking the
     * screen to draw: what a render outside a tick put there.
     */
    public function drain(): string
    {
        $ansi = $this->terminal->consumeOutput();

        return preg_replace('/\x1b(\[[0-9;?]*[ -\/]*[@-~]|\][^\x07]*\x07)/', '', $ansi) ?? $ansi;
    }

    public function root(): string
    {
        return $this->root;
    }
}

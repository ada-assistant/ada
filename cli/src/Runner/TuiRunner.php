<?php

declare(strict_types=1);

namespace Ada\Cli\Runner;

use Ada\Cli\Auth\Credentials;
use Ada\Cli\Auth\CredentialsResolver;
use Ada\Cli\Auth\CredentialStore;
use Ada\Cli\Config\Settings;
use Ada\Cli\Config\SettingsStore;
use Ada\Cli\Diagnostics\Doctor;
use Ada\Cli\Http\TlsPolicy;
use Ada\Cli\Http\UpgradeRequiredException;
use Ada\Cli\Policy\PolicyException;
use Ada\Cli\Sandbox\NoSandbox;
use Ada\Cli\Sandbox\SandboxFactory;
use Ada\Cli\Session\ChatSessionFactory;
use Ada\Cli\Session\ChatSessionInterface;
use Ada\Cli\Support\SingleInstanceLock;
use Ada\Cli\Tui\ChatScreen;
use Ada\Cli\Tui\Input\InputHistory;
use Ada\Cli\Tui\Keymap;
use Ada\Cli\Update\ReleaseChecker;
use Revolt\EventLoop;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\Tui\Tui;

/**
 * `ada`: opens a device-linked conversation rooted at the current directory (or `--root`) and hands
 * the local tools to the server for the lifetime of the TUI. Refuses a non-interactive terminal
 * outright — running the TUI without a TTY does not crash, it spins at ~99% CPU because the raw-mode
 * tick loop never settles; `ada -p` is the answer for scripts, not "this in a degraded mode".
 *
 * Connecting a device has no command of its own: when no credentials are found (or a stored token
 * turns out to be revoked), the TUI opens disconnected with a red notice inviting `/login` rather
 * than starting a device flow unasked. The local workspace/policy layer is always built up front
 * (ChatSessionFactory::prepare()), before it is known whether a session exists at all.
 */
final class TuiRunner
{
    /**
     * @param (\Closure(): bool)|null $isInteractive stdin and stdout are both terminals
     */
    public function __construct(
        private readonly CredentialsResolver $credentialsResolver,
        private readonly CredentialStore $credentialStore,
        private readonly Settings $settings,
        private readonly SettingsStore $settingsStore,
        private readonly Doctor $doctor,
        private readonly ?\Closure $isInteractive = null,
        private readonly ?ReleaseChecker $releaseChecker = null,
    ) {
    }

    public function run(RunOptions $options, SymfonyStyle $io): int
    {
        if (!($this->isInteractive ?? static fn (): bool => stream_isatty(\STDIN) && stream_isatty(\STDOUT))()) {
            $io->error('ada needs an interactive terminal. Use `ada -p "prompt"` in a script.');

            return Command::FAILURE;
        }

        $lock = SingleInstanceLock::default();
        $legacyGuard = $lock->asGuard($options->force);

        try {
            return $this->runChat($options, $io, $legacyGuard);
        } finally {
            $lock->release();
        }
    }

    private function runChat(RunOptions $options, SymfonyStyle $io, \Closure $legacyGuard): int
    {
        $insecure = TlsPolicy::resolve($io);

        // an explicit --read-only/--no-read-only wins over the stored setting, which wins over
        // the built-in default (Settings::defaults() -> 'off')
        $readOnly = $options->readOnly ?? $this->settings->readOnly();

        try {
            $runtime = ChatSessionFactory::prepare($options->rootPath(), $options->allowHome, $readOnly, withTools: true, settings: $this->settings, sandbox: $readOnly ? SandboxFactory::detect(readOnly: true) : ($options->noSandbox ? new NoSandbox() : SandboxFactory::detect()), readAnywhere: $readOnly);
        } catch (PolicyException $e) {
            $io->error($e->getMessage());

            return Command::FAILURE;
        }

        foreach ($options->sessionRules() as $rule) {
            $runtime->permissions->add($rule);
        }

        $keybindings = Keymap::sharedKeybindings();
        $tui = new Tui(keybindings: $keybindings);
        $screen = new ChatScreen($tui, $keybindings, $runtime, static fn (Credentials $credentials): ChatSessionInterface => ChatSessionFactory::connect($runtime, $credentials, $insecure)->session, $this->credentialStore, $this->settingsStore, $this->doctor, $insecure, history: InputHistory::default(), legacyInstanceGuard: $legacyGuard, color: $io->isDecorated());
        $screen->boot();
        $screen->setAvailableUpdate($this->releaseChecker?->availableUpdate());

        $credentials = $this->credentialsResolver->resolve();

        if (null !== $credentials && '' !== $credentials->token) {
            try {
                $screen->connectAtStartup($credentials);
            } catch (UpgradeRequiredException $e) {
                $io->error($e->getMessage());

                return Command::FAILURE;
            }
        } else {
            $screen->declareDisconnected($this->defaultServer());
        }

        if (null !== $options->model) {
            $screen->requestTier($options->model);
        }

        if (null !== $options->resume) {
            $screen->requestResume($options->resume);
        } elseif ($options->continue) {
            $screen->requestContinue();
        }

        // before the first message, which carries them
        if ([] !== $options->attach) {
            $screen->requestAttachments($options->attach);
        }

        // after the resume: the first message goes into the conversation that was reopened
        if (null !== $options->prompt) {
            $screen->requestInitialMessage($options->prompt);
        }

        // a `kill` or a closed terminal leaves through the same door as /quit: the terminal is given
        // back in its normal mode, the background commands are stopped and the server told
        $signals = [];
        foreach (['SIGTERM', 'SIGHUP'] as $name) {
            try {
                $signals[] = \defined($name) ? EventLoop::onSignal(\constant($name), static fn () => $tui->stop()) : null;
            } catch (\Throwable) {
                // no signal support on this runtime: the shutdown function of the Tui still restores the terminal
            }
        }

        $resume = null;
        try {
            $tui->run();
        } finally {
            foreach (array_filter($signals) as $id) {
                EventLoop::cancel($id);
            }
            $resume = $screen->conversationUuid();
            $screen->closeSession();
            // Tui::stop() restores the cursor/raw mode but never erases what it drew
            $io->write("\x1b[2J\x1b[H", false, OutputInterface::OUTPUT_RAW);
        }

        if (null !== $resume) {
            $io->writeln(\sprintf('Resume this conversation with: <info>ada --resume %s</info>', $resume));
        }

        return Command::SUCCESS;
    }

    private function defaultServer(): ?string
    {
        $server = getenv('ADA_SERVER');

        return \is_string($server) && '' !== $server ? $server : null;
    }
}

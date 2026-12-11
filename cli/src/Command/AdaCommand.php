<?php

declare(strict_types=1);

namespace Ada\Cli\Command;

use Ada\Cli\Completion\Scripts;
use Ada\Cli\Diagnostics\Doctor;
use Ada\Cli\Runner\OutputFormat;
use Ada\Cli\Runner\PrintRunner;
use Ada\Cli\Runner\RunOptions;
use Ada\Cli\Runner\TuiRunner;
use Ada\Cli\Update\SelfUpdater;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Completion\CompletionInput;
use Symfony\Component\Console\Completion\CompletionSuggestions;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * The only command: `ada` opens the chat, `ada -p` answers once and exits. Everything else the old
 * sub-commands did lives in the chat as a slash command (/login, /logout, /status, /doctor);
 * `--doctor` stays outside it because a diagnostic must work when the TUI cannot start.
 */
#[AsCommand(name: 'ada', description: 'Chat with Ada, rooted at the current directory')]
final class AdaCommand extends Command
{
    public function __construct(
        private readonly TuiRunner $tuiRunner,
        private readonly PrintRunner $printRunner,
        private readonly Doctor $doctor,
        private readonly ?SelfUpdater $updater = null,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addArgument('prompt', InputArgument::OPTIONAL, 'The first message (with -p: the whole prompt; piped input is appended to it)')
            ->addOption('print', 'p', InputOption::VALUE_NONE, 'Answer once on stdout and exit — for scripts')
            ->addOption('continue', 'c', InputOption::VALUE_NONE, "Reopen this device's most recent conversation")
            ->addOption('resume', 'r', InputOption::VALUE_REQUIRED, 'Reopen a conversation by uuid')
            ->addOption('root', null, InputOption::VALUE_REQUIRED, 'Workspace root (defaults to the current directory)', null, static function (CompletionInput $input, CompletionSuggestions $suggestions): array {
                $suggestions->suggestDirectories();

                return [];
            })
            ->addOption('allow-home', null, InputOption::VALUE_NONE, 'Allow running rooted at $HOME')
            ->addOption('read-only', null, InputOption::VALUE_NEGATABLE, 'Read-only session: readable from anywhere on the machine (secrets stay denied), nothing can be written, the shell runs in a read-only sandbox (overrides the stored setting; see /config)', null)
            ->addOption('no-sandbox', null, InputOption::VALUE_NONE, 'Run shell commands without the OS sandbox (full privileges once approved). Without a sandbox on this machine, the shell tool is not offered')
            ->addOption('attach', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'Send a file (image, PDF, document, text) with the first message (repeatable; the workspace policy applies)', null, static function (CompletionInput $input, CompletionSuggestions $suggestions): array {
                $suggestions->suggestDirectories();

                return [];
            })
            ->addOption('model', 'm', InputOption::VALUE_REQUIRED, 'The tier of a new conversation')
            ->addOption('tools', null, InputOption::VALUE_NONE, 'With -p: announce the read-only local tools')
            ->addOption('allow', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'Pre-approve the shell commands starting with these words, e.g. --allow "composer test" (repeatable; needs the OS sandbox)')
            ->addOption('allow-edits', null, InputOption::VALUE_NONE, 'Pre-approve file edits (fs_write, fs_edit) — not moves or deletions')
            ->addOption('allow-moves', null, InputOption::VALUE_NONE, 'Pre-approve moves and renames that overwrite nothing (fs_move) — not deletions')
            ->addOption('allow-network', null, InputOption::VALUE_NONE, 'Let the commands given with --allow reach the network')
            ->addOption('output', null, InputOption::VALUE_REQUIRED, 'With -p: "text" (the answer, default), "json" (answer, tool steps and approvals) or "stream-json" (one JSON line per event, then the result)', OutputFormat::Text->value, OutputFormat::values())
            ->addOption('max-turn-seconds', null, InputOption::VALUE_REQUIRED, 'With -p: how long to wait for one turn before giving up (default 180)')
            ->addOption('force', null, InputOption::VALUE_NONE, 'Start even if the instance lock file cannot be opened (bypasses a failed safety check, not an existing lock)')
            ->addOption('doctor', null, InputOption::VALUE_NONE, 'Check that this machine can run the Ada CLI, then exit')
            ->addOption('update', null, InputOption::VALUE_NONE, 'Replace this ada with the latest release (checksum verified), then exit')
            ->addOption('completion', null, InputOption::VALUE_REQUIRED, 'Print the completion script of a shell ("bash", "zsh" or "fish"), then exit', null, Scripts::SHELLS)
            ->addUsage('"explain this repo"')
            ->addUsage('-p "summarize" < diff.patch')
            ->addUsage('-p "run the tests and fix the failure" --allow "composer test" --allow-edits')
            ->addUsage('--continue')
            ->addUsage('--resume <uuid>')
            ->addUsage('--doctor')
            ->addUsage('--update')
            ->setHelp(<<<'HELP'
                <info>%command.full_name%</info> opens the chat in the current directory.
                <info>%command.full_name% "explain this repo"</info> opens it and sends that first message.
                <info>%command.full_name% -p "summarize" < diff.patch</info> prints one answer and exits (0 on success, 1 on failure, 2 on bad usage).

                Connect the device from inside the chat with /login; /help lists the other commands.
                HELP);
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        if (null !== $shell = $input->getOption('completion')) {
            return $this->printCompletionScript($input, $io, $output, (string) $shell);
        }

        if ($input->getOption('update')) {
            return $this->runUpdate($input, $io);
        }

        if ($input->getOption('doctor')) {
            return $this->doctor->printTo($io) ? Command::SUCCESS : Command::FAILURE;
        }

        try {
            $options = RunOptions::fromInput($input);
        } catch (\InvalidArgumentException $e) {
            $io->getErrorStyle()->error($e->getMessage());

            return Command::INVALID;
        }

        // stdout of `-p` is the answer alone: a pipe must never read a diagnostic
        return $options->print
            ? $this->printRunner->run($options, $io->getErrorStyle(), $output)
            : $this->tuiRunner->run($options, $io);
    }

    private function printCompletionScript(InputInterface $input, SymfonyStyle $io, OutputInterface $output, string $shell): int
    {
        $script = Scripts::for($shell);
        if (null === $script) {
            $io->getErrorStyle()->error(\sprintf('--completion takes one of "%s".', implode('", "', Scripts::SHELLS)));

            return Command::INVALID;
        }

        if (!$this->isAlone($input, 'completion')) {
            $io->getErrorStyle()->error('--completion only prints a script: it cannot be combined with a prompt or another option.');

            return Command::INVALID;
        }

        $output->write($script, false, OutputInterface::OUTPUT_RAW);

        return Command::SUCCESS;
    }

    private function runUpdate(InputInterface $input, SymfonyStyle $io): int
    {
        if (!$this->isAlone($input, 'update')) {
            $io->getErrorStyle()->error('--update cannot be combined with a prompt or another option.');

            return Command::INVALID;
        }

        if (!$this->updater instanceof SelfUpdater) {
            $io->getErrorStyle()->error('Updating is not available here.');

            return Command::FAILURE;
        }

        $result = $this->updater->update();
        if ($result->ok) {
            $io->writeln($result->message);

            return Command::SUCCESS;
        }

        $io->getErrorStyle()->error($result->message);

        return Command::FAILURE;
    }

    // the option given alone: no prompt and no other option away from its default
    private function isAlone(InputInterface $input, string $name): bool
    {
        $others = array_filter(
            $this->getNativeDefinition()->getOptions(),
            static fn (InputOption $option): bool => $name !== $option->getName() && $input->getOption($option->getName()) !== $option->getDefault(),
        );

        return [] === $others && null === $input->getArgument('prompt');
    }
}

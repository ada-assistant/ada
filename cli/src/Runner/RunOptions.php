<?php

declare(strict_types=1);

namespace Ada\Cli\Runner;

use Ada\Cli\Policy\PermissionRule;
use Ada\Cli\Policy\PermissionRules;
use Ada\Cli\Policy\PermissionStore;
use Ada\Cli\Session\PrintToolOptions;
use Symfony\Component\Console\Input\InputInterface;

/**
 * What `ada` was asked to do, once the command line is read and checked.
 */
final readonly class RunOptions
{
    // a turn that long is a job for a scheduled task, not for a command that holds a terminal
    public const int MAX_TURN_SECONDS = 3600;

    public function __construct(
        public ?string $prompt = null,
        public bool $print = false,
        public bool $continue = false,
        public ?string $resume = null,
        public ?string $root = null,
        public bool $allowHome = false,
        public ?bool $readOnly = null,
        public bool $tools = false,
        public bool $force = false,
        public bool $noSandbox = false,
        public ?string $model = null,
        /** @var list<list<string>> the words of each `--allow` prefix, already checked */
        public array $allow = [],
        public bool $allowEdits = false,
        public bool $allowMoves = false,
        public bool $allowNetwork = false,
        public OutputFormat $output = OutputFormat::Text,
        // how long -p waits for one turn before giving up; null keeps the default
        public ?int $maxTurnSeconds = null,
        /** @var list<string> the files `--attach` sends with the first message */
        public array $attach = [],
    ) {
    }

    /**
     * @throws \InvalidArgumentException when the options contradict each other
     */
    public static function fromInput(InputInterface $input): self
    {
        $prompt = $input->getArgument('prompt');
        $root = $input->getOption('root');
        $resume = $input->getOption('resume');
        $readOnly = $input->getOption('read-only');
        $model = $input->getOption('model');
        $output = $input->getOption('output');

        $options = new self(
            prompt: \is_string($prompt) && '' !== trim($prompt) ? $prompt : null,
            print: (bool) $input->getOption('print'),
            continue: (bool) $input->getOption('continue'),
            resume: \is_string($resume) && '' !== $resume ? $resume : null,
            root: \is_string($root) && '' !== $root ? $root : null,
            allowHome: (bool) $input->getOption('allow-home'),
            readOnly: \is_bool($readOnly) ? $readOnly : null,
            tools: (bool) $input->getOption('tools'),
            force: (bool) $input->getOption('force'),
            noSandbox: (bool) $input->getOption('no-sandbox'),
            model: \is_string($model) && '' !== trim($model) ? trim($model) : null,
            allow: self::allowedPrefixes($input->getOption('allow')),
            allowEdits: (bool) $input->getOption('allow-edits'),
            allowMoves: (bool) $input->getOption('allow-moves'),
            allowNetwork: (bool) $input->getOption('allow-network'),
            output: \is_string($output) && '' !== $output ? OutputFormat::tryFrom($output) ?? throw new \InvalidArgumentException('--output must be "text", "json" or "stream-json".') : OutputFormat::Text,
            maxTurnSeconds: self::maxTurnSeconds($input->getOption('max-turn-seconds')),
            attach: self::attachedPaths($input->getOption('attach')),
        );
        $options->assertConsistent();

        return $options;
    }

    /**
     * What `-p` announces: a flag that pre-approves a write also offers the tool it applies to.
     */
    public function printTools(): PrintToolOptions
    {
        return new PrintToolOptions($this->tools, $this->allowEdits || $this->allowMoves, [] !== $this->allow, $this->noSandbox, true === $this->readOnly);
    }

    /**
     * The "don't ask again" rules the flags stand for, for this run only.
     *
     * @return list<PermissionRule>
     */
    public function sessionRules(): array
    {
        $rules = array_map(fn (array $words): PermissionRule => new PermissionRule(PermissionRule::SHELL_RUN, $words, $this->allowNetwork, false), $this->allow);
        if ($this->allowEdits) {
            $rules[] = new PermissionRule(PermissionRule::FS_WRITE, [], false, false);
        }

        if ($this->allowMoves) {
            $rules[] = new PermissionRule(PermissionRule::FS_MOVE, [], false, false);
        }

        return $rules;
    }

    public function json(): bool
    {
        return OutputFormat::Text !== $this->output;
    }

    public function rootPath(): string
    {
        return $this->root ?? (getcwd() ?: '.');
    }

    /**
     * @return list<string>
     */
    private static function attachedPaths(mixed $value): array
    {
        $paths = [];
        foreach (\is_array($value) ? $value : [] as $path) {
            if (!\is_string($path) || '' === trim($path)) {
                throw new \InvalidArgumentException('--attach needs the path of a file.');
            }
            $paths[] = $path;
        }

        return $paths;
    }

    private function assertConsistent(): void
    {
        if ([] !== $this->attach && ($this->continue || null !== $this->resume)) {
            throw new \InvalidArgumentException('--attach goes with the first message of a new conversation: use /attach in a conversation that is continued or resumed.');
        }

        if ($this->continue && null !== $this->resume) {
            throw new \InvalidArgumentException('--continue and --resume cannot be used together.');
        }

        if ($this->tools && !$this->print) {
            throw new \InvalidArgumentException('--tools only applies to print mode (-p): the interactive chat always announces its tools.');
        }

        if (null !== $this->model && ($this->continue || null !== $this->resume)) {
            throw new \InvalidArgumentException('--model picks the model of a new conversation: a conversation that is continued or resumed keeps its own.');
        }

        if ($this->print && false === $this->readOnly) {
            throw new \InvalidArgumentException('--no-read-only cannot be combined with -p: print mode only offers a write tool that --allow-edits, --allow-moves or --allow pre-approves.');
        }

        if (true === $this->readOnly && ($this->allowEdits || $this->allowMoves || [] !== $this->allow || $this->allowNetwork || $this->noSandbox)) {
            throw new \InvalidArgumentException('--read-only cannot be combined with --allow, --allow-edits, --allow-moves, --allow-network or --no-sandbox: nothing can be written, and the shell always runs under the OS sandbox.');
        }

        if ($this->allowNetwork && [] === $this->allow) {
            throw new \InvalidArgumentException('--allow-network only widens the commands given with --allow.');
        }

        if (!$this->print && OutputFormat::Text !== $this->output) {
            throw new \InvalidArgumentException('--output only applies to print mode (-p).');
        }

        if (!$this->print && null !== $this->maxTurnSeconds) {
            throw new \InvalidArgumentException('--max-turn-seconds only applies to print mode (-p): the chat waits as long as you do.');
        }
    }

    private static function maxTurnSeconds(mixed $given): ?int
    {
        if (null === $given) {
            return null;
        }

        if (!\is_string($given) || 1 !== preg_match('/^\d{1,5}$/', $given) || (int) $given < 1 || (int) $given > self::MAX_TURN_SECONDS) {
            throw new \InvalidArgumentException(\sprintf('--max-turn-seconds takes a number of seconds between 1 and %d.', self::MAX_TURN_SECONDS));
        }

        return (int) $given;
    }

    /**
     * @return list<list<string>>
     */
    private static function allowedPrefixes(mixed $given): array
    {
        $rules = new PermissionRules('/', new PermissionStore(null));
        $prefixes = [];
        foreach (\is_array($given) ? $given : [] as $prefix) {
            $words = \is_string($prefix) ? $rules->validatePrefix($prefix) : null;
            if (null === $words) {
                throw new \InvalidArgumentException(\sprintf('--allow "%s" cannot be pre-approved: give the command and its subcommand (`composer test`, not `composer`), without flags, paths, chains or a command that deletes, moves, escalates or runs arbitrary code.', \is_string($prefix) ? $prefix : ''));
            }
            $prefixes[] = $words;
        }

        return $prefixes;
    }
}

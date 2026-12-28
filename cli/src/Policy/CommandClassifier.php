<?php

declare(strict_types=1);

namespace Ada\Cli\Policy;

/**
 * Sorts a shell command line into "provably only reads" (a closed list of commands and flags, run
 * by `shell_read` without asking), "ask the human" (everything else) and "never" (CommandPolicy's
 * deny patterns). It errs towards asking: anything it cannot read with certainty — a redirection,
 * a substitution, an unknown command or flag — is NeedsApproval, so a mistake here costs a prompt,
 * not a side effect. The OS sandbox still bounds whatever does run.
 */
final readonly class CommandClassifier
{
    /**
     * Commands with no write or exec capability of their own, mapped to the flags that give them
     * one (`sort -o`, `tree -o`). A long flag also matches its abbreviations (`--out` is `--output`).
     *
     * @var array<string, list<string>>
     */
    private const array READ_ONLY_COMMANDS = [
        'ls' => [], 'cat' => [], 'head' => [], 'tail' => ['-f', '-F', '--follow'], 'wc' => [], 'pwd' => [],
        'which' => [], 'file' => ['-C', '--compile'], 'stat' => [], 'diff' => [], 'echo' => [], 'basename' => [], 'dirname' => [],
        'realpath' => [], 'du' => [], 'uniq' => [], 'cut' => [], 'tree' => ['-o', '-R'],
        'sort' => ['-o', '--output', '-T', '--temporary-directory', '--compress-program'],
        'shasum' => [], 'md5' => [], 'md5sum' => [], 'sha1sum' => [], 'sha256sum' => [],
        'grep' => [], 'rg' => ['--pre', '--pre-glob', '--hostname-bin'],
        'date' => ['-s', '--set'], 'true' => [], 'false' => [], 'test' => [], 'whoami' => [], 'uname' => [], 'nl' => [], 'tr' => [],
        'column' => [], 'comm' => [], 'cmp' => [], 'df' => [], 'jq' => [], 'tac' => [], 'rev' => [], 'printf' => [],
    ];

    private const array FIND_UNSAFE_FLAGS = ['-exec', '-execdir', '-ok', '-okdir', '-delete', '-fprint', '-fprint0', '-fprintf', '-fls'];

    private const array GIT_READ_ONLY_SUBCOMMANDS = ['status', 'diff', 'log', 'show', 'blame', 'rev-parse', 'ls-files', 'branch', 'grep', 'describe', 'shortlog', 'ls-tree', 'cat-file', 'merge-base', 'rev-list', 'name-rev', 'tag', 'stash', 'remote', 'worktree', 'reflog'];

    /** the subcommands that also write: only these exact forms of theirs read */
    private const array GIT_LISTING_FORMS = [
        'tag' => [[], ['-l'], ['--list'], ['-n']],
        'stash' => [['list'], ['show'], ['show', '-p']],
        'remote' => [[], ['-v'], ['--verbose']],
        'worktree' => [['list']],
        'reflog' => [[], ['show']],
    ];

    // what a line may carry besides words and operators: a stream sent nowhere, or errors joined to the output
    private const string HARMLESS_REDIRECTION = '~(?<=\s|^)(?:[12]?>\s?/dev/null|&>\s?/dev/null|2>&1)(?=\s|$|[|;&])~';

    private const array GIT_BRANCH_LISTING_FLAGS = ['-a', '-r', '-v', '-vv', '--list', '--show-current', '--all', '--remotes', '--verbose'];

    public function __construct(private CommandPolicy $policy = new CommandPolicy())
    {
    }

    public function classify(string $command): CommandClass
    {
        if (!$this->policy->isAllowed($command)) {
            return CommandClass::Forbidden;
        }

        $segments = self::splitSegments(preg_replace(self::HARMLESS_REDIRECTION, ' ', $command) ?? $command);
        if (null === $segments || [] === $segments) {
            return CommandClass::NeedsApproval;
        }

        foreach ($segments as $words) {
            if (!self::isReadOnlySegment($words)) {
                return CommandClass::NeedsApproval;
            }
        }

        return CommandClass::ReadOnly;
    }

    /**
     * Splits on the unquoted `| || && ;` and newline operators. Null as soon as the line holds
     * anything beyond plain words and those operators: redirection, background `&`, grouping,
     * command or process substitution (the latter two also inside double quotes, where the shell
     * still expands them), a `$'…'` or `$"…"` string the shell rewrites, a control character, or a
     * glob that could expand to a flag (it opens the word, or the word starts with a dash).
     *
     * @return list<list<string>>|null
     */
    public static function splitSegments(string $command): ?array
    {
        $segments = [];
        $words = [];
        $word = '';
        $inWord = false;
        $quote = null;
        $length = \strlen($command);

        for ($i = 0; $i < $length; ++$i) {
            $char = $command[$i];

            if (("\n" !== $char && "\t" !== $char && \ord($char) < 0x20) || "\x7f" === $char) {
                return null;
            }

            if ("'" === $quote) {
                if ("'" === $char) {
                    $quote = null;
                } else {
                    $word .= $char;
                }
                continue;
            }

            if ('\\' === $char) {
                if ($i + 1 >= $length) {
                    return null;
                }
                $word .= $command[++$i];
                $inWord = true;
                continue;
            }

            if ('`' === $char || ('$' === $char && '(' === ($command[$i + 1] ?? ''))) {
                return null;
            }

            if ('"' === $quote) {
                if ('"' === $char) {
                    $quote = null;
                } else {
                    $word .= $char;
                }
                continue;
            }

            if ('$' === $char && \in_array($command[$i + 1] ?? '', ["'", '"'], true)) {
                return null;
            }

            // after the `=` of a long flag the name is fixed: `--include=*.php` cannot turn into another flag
            if (str_contains('*?[', $char) && ('' === $word || ('-' === $word[0] && !(str_starts_with($word, '--') && str_contains($word, '='))))) {
                return null;
            }

            if ("'" === $char || '"' === $char) {
                $quote = $char;
                $inWord = true;
                continue;
            }

            if (str_contains('<>(){}', $char)) {
                return null;
            }

            if (' ' === $char || "\t" === $char) {
                if ($inWord) {
                    $words[] = $word;
                    $word = '';
                    $inWord = false;
                }
                continue;
            }

            if (str_contains("|&;\n", $char)) {
                if ($inWord) {
                    $words[] = $word;
                    $word = '';
                    $inWord = false;
                }
                $next = $command[$i + 1] ?? '';
                if ('&' === $char && '&' !== $next && '&' !== ($command[$i - 1] ?? '')) {
                    return null;
                }
                if (($char === $next) && ('|' === $char || '&' === $char)) {
                    ++$i;
                }
                if ([] === $words) {
                    return null;
                }
                $segments[] = $words;
                $words = [];
                continue;
            }

            $word .= $char;
            $inWord = true;
        }

        if (null !== $quote) {
            return null;
        }

        if ($inWord) {
            $words[] = $word;
        }
        if ([] !== $words) {
            $segments[] = $words;
        }

        return $segments;
    }

    /**
     * @param list<string> $words
     */
    private static function isReadOnlySegment(array $words): bool
    {
        $name = $words[0];
        $arguments = \array_slice($words, 1);

        if (isset(self::READ_ONLY_COMMANDS[$name])) {
            // `uniq in out` writes its second operand
            if ('uniq' === $name && (\in_array('--', $arguments, true) || \count(array_filter($arguments, static fn (string $argument): bool => '-' === $argument || !str_starts_with($argument, '-'))) > 1)) {
                return false;
            }

            return !self::carriesFlag($arguments, self::READ_ONLY_COMMANDS[$name]);
        }

        return match ($name) {
            'find' => [] === array_intersect(self::FIND_UNSAFE_FLAGS, $arguments),
            'git' => self::isReadOnlyGit($arguments),
            // moves the following commands, changes nothing
            'cd' => 1 === \count($arguments) && !str_starts_with($arguments[0], '-'),
            // printing a range of lines is the one thing sed does without a way to write or run (`w`, `e`)
            'sed' => 2 <= \count($arguments) && '-n' === $arguments[0] && 1 === preg_match('/^\d+(,\d+)?p$/', $arguments[1]) && [] === array_filter(\array_slice($arguments, 2), static fn (string $argument): bool => str_starts_with($argument, '-')),
            // a syntax check runs nothing of the file
            'php' => \in_array($arguments, [['-v'], ['--version']], true) || (2 === \count($arguments) && '-l' === $arguments[0] && !str_starts_with($arguments[1], '-')),
            'node' => \in_array($arguments, [['-v'], ['--version']], true),
            'npm' => \in_array($arguments[0] ?? '', ['ls', 'list'], true),
            default => false,
        };
    }

    /**
     * @param list<string> $arguments
     * @param list<string> $unsafe
     */
    private static function carriesFlag(array $arguments, array $unsafe): bool
    {
        foreach (self::flagNames($arguments) as $flag) {
            foreach ($unsafe as $candidate) {
                if ($flag === $candidate || (\strlen($flag) > 2 && str_starts_with($flag, '--') && str_starts_with($candidate, $flag))) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * `--output=x` counts as `--output`, `-ro` as `-r` and `-o`.
     *
     * @param list<string> $arguments
     *
     * @return list<string>
     */
    private static function flagNames(array $arguments): array
    {
        $names = [];
        foreach ($arguments as $argument) {
            if (str_starts_with($argument, '-')) {
                $flag = explode('=', $argument, 2)[0];
                $names[] = $flag;
                if (!str_starts_with($flag, '--')) {
                    // a cluster such as `-ro` carries `-r` and `-o`
                    foreach (str_split(substr($flag, 1)) as $letter) {
                        $names[] = '-'.$letter;
                    }
                }
            }
        }

        return $names;
    }

    /**
     * @param list<string> $arguments
     */
    private static function isReadOnlyGit(array $arguments): bool
    {
        // a flag before the subcommand (`-c`, `--exec-path`) can change what runs; `-C <dir>` only says where
        while ('-C' === ($arguments[0] ?? null) && isset($arguments[1]) && !str_starts_with($arguments[1], '-')) {
            $arguments = \array_slice($arguments, 2);
        }
        $subcommand = $arguments[0] ?? '';
        if (!\in_array($subcommand, self::GIT_READ_ONLY_SUBCOMMANDS, true)) {
            return false;
        }

        $rest = \array_slice($arguments, 1);
        foreach ($rest as $argument) {
            if (str_starts_with($argument, '--output') || str_starts_with($argument, '--ext-diff') || str_starts_with($argument, '--exec') || str_starts_with($argument, '--open-files-in-pager') || 1 === preg_match('/^-[a-zA-Z]*O/', $argument)) {
                return false;
            }
        }

        if (isset(self::GIT_LISTING_FORMS[$subcommand])) {
            return \in_array($rest, self::GIT_LISTING_FORMS[$subcommand], true);
        }

        // `git branch <name>` creates, `-d`/`-m`/`-c` delete or copy: only the listing forms
        return 'branch' !== $subcommand || [] === array_diff($rest, self::GIT_BRANCH_LISTING_FLAGS);
    }
}

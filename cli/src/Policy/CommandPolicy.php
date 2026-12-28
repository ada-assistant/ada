<?php

declare(strict_types=1);

namespace Ada\Cli\Policy;

/**
 * `shell_run` is always approved by a human server-side (it is never `readOnlyHint: true`) — this is the second, independent veto: a command matching one of these patterns is
 * refused even after approval. Extended, never replaced, by `~/.config/ada/policy.json`'s
 * `deny_commands` (plain substrings, not regex — a hand-edited config file should not have to
 * carry valid PCRE) and, optionally, `allow_commands` for a strict allow-list mode.
 *
 * None of this is a sandbox. `shell_run` executes a real shell with the user's full privileges —
 * the deny patterns below are a UX guard rail against an approved-by-mistake command
 * (`curl … | sh`, `sudo …`, the literal shapes a human is likely to actually type or paste), not a
 * security boundary: quoting, `$(…)`, command substitution, or an alias can all defeat a regex
 * without even trying, and no finite pattern list closes that gap. The real security boundary is
 * the human reading the approval card before clicking "Approve" — see `Ada\Cli\Tui\ApprovalCard`.
 */
final readonly class CommandPolicy
{
    /** @var list<string> */
    private const array DEFAULT_DENY_PATTERNS = [
        '#\bsudo\b#i',
        '#\bmkfs(\.[a-z0-9]+)?\b#i',
        '#\bdd\s+if=#i',
        '#>\s*/dev/(sd|nvme|disk|hd)#i',
        '#\|\s*(sh|bash|zsh)\b#i',
        '#\bchmod\s+(-[a-zA-Z]+\s+)*777\b#',
    ];

    /**
     * @param list<string> $extraDeny
     * @param list<string> $allowlist
     */
    public function __construct(
        private array $extraDeny = [],
        private array $allowlist = [],
    ) {
    }

    // shell metacharacters an allow-list must refuse outright: none of them are "the command",
    // they are what would let a command matching the allow-list smuggle a second, unlisted one in
    // behind it (`git status; curl … | sh` passes an allowlist of ["git "] on a substring check)
    private const string SHELL_METACHARACTER_PATTERN = '/[;&|`\n]|\$\(|<\(/';

    public function isAllowed(string $command): bool
    {
        $spoken = self::withoutInertText($command);

        foreach (preg_split('/&&|\|\||[;|\n]/', $spoken) ?: [] as $segment) {
            if ($this->removesTheFilesystemRoot($segment)) {
                return false;
            }
        }

        foreach (self::DEFAULT_DENY_PATTERNS as $pattern) {
            if (1 === preg_match($pattern, $spoken)) {
                return false;
            }
        }

        // the user's own strings are looked for everywhere: they wrote them to be found
        foreach ($this->compiledExtra() as $pattern) {
            if (1 === preg_match($pattern, $command)) {
                return false;
            }
        }

        if ([] === $this->allowlist) {
            return true;
        }

        // a strict allow-list is meaningless if the command can chain a second, unlisted one
        // after it — see SHELL_METACHARACTER_PATTERN's own note
        if (1 === preg_match(self::SHELL_METACHARACTER_PATTERN, $command)) {
            return false;
        }

        // a real prefix of *tokens* ("git status" matches "git status --short" but not "git
        // statuses"), not a raw substring anywhere in the string — the previous str_contains()
        // let "git status; curl … | sh" straight through an allowlist of ["git "], since the
        // allowed string genuinely does occur somewhere in it
        $commandTokens = preg_split('/\s+/', trim($command)) ?: [];

        foreach ($this->allowlist as $allowed) {
            $allowedTokens = preg_split('/\s+/', trim($allowed)) ?: [];
            if ([] !== $allowedTokens && \array_slice($commandTokens, 0, \count($allowedTokens)) === $allowedTokens) {
                return true;
            }
        }

        return false;
    }

    /**
     * The command without what it only quotes: `grep sudo README.md`'s pattern or a commit message is
     * text, not something that runs. Kept whole when a shell or an interpreter is handed a string to run (`sh -c`, `eval`,
     * `xargs`, `python -c`), and a double-quoted string the shell still expands (`$(…)`, a backtick) is kept too.
     */
    private static function withoutInertText(string $command): string
    {
        $unquoted = preg_replace(['/\'[^\']*\'/', '/"(?:[^"\\\\$`]|\\\\.)*"/'], ' "" ', $command) ?? $command;
        // the pattern a search command is given is its first plain word: inert as well
        $spoken = preg_replace('/(^|&&|\|\||[;|\n])(\s*(?:grep|rg|ag|ack)\b(?:\s+-{1,2}[^\s]+)*)\s+[^\s-][^\s|;&]*/', '$1$2 ""', $unquoted) ?? $unquoted;

        return 1 === preg_match('/\b(sh|bash|zsh|dash|ksh|fish|eval|xargs|exec|watch|ssh|su|env|nohup|time|python[0-9.]*|perl|ruby|node|php|awk|osascript)\b/i', $spoken) ? $command : $spoken;
    }

    /**
     * `rm -rf /`, `rm -fr /`, `rm -r -f /` — flags can combine or split in any order, so a single
     * regex chases its own tail. Tokenizing and checking the three ingredients independently
     * (recursive flag, force flag, a bare "/" argument) is what actually generalizes.
     */
    private function removesTheFilesystemRoot(string $command): bool
    {
        if (!preg_match('/\brm\b/i', $command)) {
            return false;
        }

        $hasRecursive = false;
        $hasForce = false;
        $targetsRoot = false;

        foreach (preg_split('/\s+/', trim($command)) ?: [] as $token) {
            $lower = strtolower($token);

            if (1 === preg_match('/^-[a-zA-Z]+$/', $token)) {
                $hasRecursive = $hasRecursive || str_contains($lower, 'r');
                $hasForce = $hasForce || str_contains($lower, 'f');
            } elseif ('--recursive' === $lower) {
                $hasRecursive = true;
            } elseif ('--force' === $lower) {
                $hasForce = true;
            } elseif ('--force-recursive' === $lower || '--recursive-force' === $lower) {
                $hasRecursive = true;
                $hasForce = true;
            } elseif ('/' === $token || '/*' === $token) {
                // "/" — remove the root itself; "/*" — a glob that expands to every entry in it,
                // just as destructive
                $targetsRoot = true;
            }
        }

        return $hasRecursive && $hasForce && $targetsRoot;
    }

    /**
     * @return list<string>
     */
    private function compiledExtra(): array
    {
        return array_map(
            static fn (string $needle): string => '#'.preg_quote($needle, '#').'#i',
            $this->extraDeny,
        );
    }
}

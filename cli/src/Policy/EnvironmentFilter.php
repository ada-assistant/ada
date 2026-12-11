<?php

declare(strict_types=1);

namespace Ada\Cli\Policy;

/**
 * The environment a `shell_run` subprocess inherits: everything the CLI process itself has,
 * minus any variable whose name carries a credential-shaped substring (a deny-list of names: a minimal allow-list of `PATH`/`HOME`/`LANG`/`TERM` breaks
 * version-manager shims like `nvm`/`pyenv` that inject themselves into a much larger set of
 * variables).
 */
final class EnvironmentFilter
{
    /** @var list<string> */
    private const array DENY_SUBSTRINGS = [
        'TOKEN', 'SECRET', 'PASSWORD', 'PASS', 'KEY', 'AWS_', 'GITHUB_', 'ADA_',
        '_URL', '_URI', '_DSN', '_PWD', 'CREDENTIAL', 'AUTH', 'SESSION', 'COOKIE', 'PRIVATE',
    ];

    /**
     * Exact names, not substrings: unlike the deny list above, these commonly occur as legitimate,
     * unrelated variables when matched as a mere substring (`NODE_ENV`, most obviously) — but
     * present verbatim, each one can redirect what an *approved* command actually executes: a
     * dynamic loader hook, a shell startup file sourced on every invocation, an injected prompt
     * or askpass command. `SSH_AUTH_SOCK` needs no entry here — it already matches `AUTH` above.
     *
     * @var list<string>
     */
    private const array DENY_EXACT_NAMES = [
        'LD_PRELOAD', 'LD_AUDIT', 'DYLD_INSERT_LIBRARIES', 'DYLD_LIBRARY_PATH',
        'BASH_ENV', 'ENV', 'PROMPT_COMMAND', 'GIT_SSH_COMMAND', 'GIT_ASKPASS',
        'NODE_OPTIONS', 'PYTHONSTARTUP',
    ];

    /**
     * @return array<string, string>
     */
    public static function filtered(): array
    {
        $filtered = [];
        foreach (getenv() as $name => $value) {
            if (!self::isSensitive($name)) {
                $filtered[$name] = $value;
            }
        }

        return $filtered;
    }

    /**
     * The environment to hand to Symfony\Process, which completes whatever it is given with the
     * parent's own variables: leaving a name out is not enough, only `false` unsets it.
     *
     * @return array<string, string|false>
     */
    public static function forProcess(): array
    {
        $environment = self::filtered();
        foreach (array_keys(getenv() + $_ENV + $_SERVER) as $name) {
            if (\is_string($name) && self::isSensitive($name)) {
                $environment[$name] = false;
            }
        }

        return $environment;
    }

    private static function isSensitive(string $name): bool
    {
        $upper = strtoupper($name);

        if (\in_array($upper, self::DENY_EXACT_NAMES, true)) {
            return true;
        }

        foreach (self::DENY_SUBSTRINGS as $needle) {
            if (str_contains($upper, $needle)) {
                return true;
            }
        }

        return false;
    }
}

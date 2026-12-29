<?php

declare(strict_types=1);

namespace Ada\Cli\Policy;

/**
 * What the user already said yes to for this workspace: the rules loaded from the PermissionStore
 * plus the ones granted for this session only. They decide nothing on their own — a covered call
 * is still answered through the same ApprovalLedger entry as a human click — and a command
 * CommandClassifier forbids is never covered.
 */
final class PermissionRules
{
    /**
     * Commands that must never be waved through by a prefix: they delete, move, escalate, reach out
     * or run whatever they are handed.
     */
    private const array NEVER_REMEMBERED = [
        'rm', 'rmdir', 'mv', 'dd', 'chmod', 'chown', 'sudo', 'su', 'doas', 'curl', 'wget', 'nc', 'ssh', 'scp', 'rsync',
        'sh', 'bash', 'zsh', 'fish', 'eval', 'exec', 'xargs', 'env', 'kill', 'killall', 'truncate', 'shred', 'find',
        'python', 'python3', 'perl', 'ruby', 'node', 'php', 'npx', 'bunx', 'docker',
        'tee', 'cp', 'ln', 'sed', 'awk', 'tar', 'osascript', 'open', 'security', 'crontab', 'launchctl',
        'timeout', 'nice', 'nohup', 'command', 'time', 'watch', 'builtin',
    ];

    private const array NEVER_REMEMBERED_GIT = ['push', 'reset', 'clean', 'checkout', 'restore', 'rebase', 'rm', 'branch', 'tag', 'stash', 'merge', 'filter-branch', 'config', 'submodule', 'worktree'];

    /** a second word that hands the rest of the line to whatever it names (`npm run x`, `uv run x`, `composer exec x`) */
    private const array NEVER_REMEMBERED_SECOND = ['run', 'exec', 'x', 'dlx', 'config'];

    /** run a script of the project when their first argument is one (`php bin/console`, `node scripts/build.js`) */
    private const array SCRIPT_RUNNERS = ['php', 'node', 'python', 'python3', 'ruby', 'perl'];

    /**
     * the `docker compose` commands that act on the services as they exist; never `run` or `cp`, which mount and copy at will,
     * nor `up` or `build`, which create them from a compose file an approved edit may have rewritten (the daemon is outside the sandbox).
     */
    private const array DOCKER_COMPOSE_REMEMBERED = ['ps', 'logs', 'config', 'images', 'top', 'ls', 'exec', 'down', 'restart', 'stop', 'start', 'pull'];

    /** @var list<PermissionRule> */
    private array $rules;

    public function __construct(
        private readonly string $workspaceRoot,
        private readonly PermissionStore $store,
        private readonly CommandClassifier $classifier = new CommandClassifier(),
    ) {
        $this->rules = $store->load($workspaceRoot);
    }

    /**
     * @return list<PermissionRule>
     */
    public function all(): array
    {
        return $this->rules;
    }

    public function loadError(): ?string
    {
        return $this->store->loadError();
    }

    /**
     * @param array<mixed> $arguments
     */
    private static function namesAgentsFolder(array $arguments): bool
    {
        foreach ($arguments as $key => $value) {
            if (\is_array($value) ? self::namesAgentsFolder($value) : \in_array($key, ['path', 'from', 'to', 'into'], true) && \is_string($value) && 1 === preg_match('#(^|/)\.agents(/|$)#i', str_replace('\\', '/', $value))) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array<string, mixed> $arguments
     */
    public function forbids(string $tool, array $arguments): bool
    {
        return PermissionRule::SHELL_RUN === $tool && CommandClass::Forbidden === $this->classifier->classify((string) ($arguments['command'] ?? ''));
    }

    /**
     * @param array<string, mixed> $arguments
     */
    public function coveringRule(string $tool, array $arguments): ?PermissionRule
    {
        // what the project attaches to ada (its hooks, its MCP servers, its commands): a rule given for ordinary files never rewrites it
        if ((PermissionRule::isFileEdit($tool) || PermissionRule::FS_MOVE === $tool) && self::namesAgentsFolder($arguments)) {
            return null;
        }

        if (PermissionRule::isFileEdit($tool)) {
            return $this->firstRule(static fn (PermissionRule $rule): bool => PermissionRule::FS_WRITE === $rule->tool);
        }

        // never a move that replaces a file: the card of that one is always seen
        if (PermissionRule::FS_MOVE === $tool) {
            return true === ($arguments['overwrite'] ?? false) ? null : $this->firstRule(static fn (PermissionRule $rule): bool => PermissionRule::FS_MOVE === $rule->tool);
        }

        if (PermissionRule::isServerTool($tool)) {
            return $this->firstRule(static fn (PermissionRule $rule): bool => $rule->tool === $tool);
        }

        // a task outlives the turn: whatever a rule remembered about the command, this is approved on its own
        if (PermissionRule::SHELL_RUN !== $tool || true === ($arguments['background'] ?? false) || $this->forbids($tool, $arguments)) {
            return null;
        }

        $segments = CommandClassifier::splitSegments((string) ($arguments['command'] ?? ''));
        if (null === $segments || [] === $segments) {
            return null;
        }

        // a one-word rule was offered for a read-only command: it never covers a form of it that is not
        $readOnly = CommandClass::ReadOnly === $this->classifier->classify((string) ($arguments['command'] ?? ''));
        $network = true === ($arguments['network'] ?? false);
        $used = null;
        foreach ($segments as $words) {
            $rule = $this->firstRule(static fn (PermissionRule $rule): bool => PermissionRule::SHELL_RUN === $rule->tool
                && (!$network || $rule->network)
                && ($readOnly || \count($rule->prefix) > 1 || self::isProjectScript($rule->prefix[0]))
                && \array_slice($words, 0, \count($rule->prefix)) === $rule->prefix);
            if (null === $rule) {
                return null;
            }
            $used ??= $rule;
        }

        return $used;
    }

    /**
     * The words a "don't ask again" would remember, or null when none is safe to offer: two words
     * (`npm test`, `git commit`) of a single plain command, or one word of a read-only command.
     *
     * @return list<string>|null
     */
    public function suggestPrefix(string $command): ?array
    {
        $segments = CommandClassifier::splitSegments($command);
        if (null === $segments || 1 !== \count($segments) || CommandClass::Forbidden === $this->classifier->classify($command)) {
            return null;
        }

        $words = $segments[0];
        $first = $words[0];
        $second = $words[1] ?? null;
        $third = $words[2] ?? null;

        // a script of the project is as much the project's own as `make test`: itself, or with its sub-command
        if (self::isProjectScript($first)) {
            return self::isPlainWord($second) ? [$first, $second] : [$first];
        }
        // `python3 manage.py`, `php artisan`: a file of the working directory is a script of the project too
        if (\in_array($first, self::SCRIPT_RUNNERS, true) && null !== $second && (self::isProjectScript($second) || 1 === preg_match('/^[A-Za-z0-9_][A-Za-z0-9_-]*(\.[a-z0-9]+)?$/', $second))) {
            return self::isPlainWord($third) ? [$first, $second, $third] : [$first, $second];
        }
        if ('docker' === $first && 'compose' === $second && \in_array($third, self::DOCKER_COMPOSE_REMEMBERED, true)) {
            return [$first, $second, $third];
        }

        if (\in_array($first, self::NEVER_REMEMBERED, true) || 1 === preg_match('#[/=]#', $first)) {
            return null;
        }

        if (self::isPlainWord($second)) {
            if ('git' === $first && \in_array($second, self::NEVER_REMEMBERED_GIT, true)) {
                return null;
            }
            if (\in_array($second, self::NEVER_REMEMBERED_SECOND, true)) {
                // `npm run test`, `composer exec phpunit`: the script it names is remembered, never the launcher alone
                return 'config' !== $second && self::isPlainWord($third) ? [$first, $second, $third] : null;
            }

            return [$first, $second];
        }

        return CommandClass::ReadOnly === $this->classifier->classify($command) ? [$first] : null;
    }

    // a file inside the project, named by a relative path: `bin/console`, `vendor/bin/phpunit`, `./gradlew`
    private static function isProjectScript(string $word): bool
    {
        return 1 === preg_match('#^(\./)?[A-Za-z0-9_][A-Za-z0-9_.-]*(/[A-Za-z0-9_][A-Za-z0-9_.-]*)+$|^\./[A-Za-z0-9_][A-Za-z0-9_.-]*$#', $word) && !str_contains($word, '..');
    }

    // a sub-command or a script name: no flag, no path, nothing the shell expands
    private static function isPlainWord(?string $word): bool
    {
        return null !== $word && !str_starts_with($word, '-') && 1 !== preg_match('#[/.\\\\~$*?=]#', $word);
    }

    /**
     * A prefix typed by hand (`--allow "composer test"`) is accepted only if it is exactly what a
     * "don't ask again" could have offered, so a flag can never remember more than a click could.
     *
     * @return list<string>|null the words, or null when this prefix may not be pre-approved
     */
    public function validatePrefix(string $prefix): ?array
    {
        $words = preg_split('/\s+/', trim($prefix), -1, \PREG_SPLIT_NO_EMPTY);
        if (false === $words || [] === $words) {
            return null;
        }

        return $this->suggestPrefix(implode(' ', $words)) === $words ? $words : null;
    }

    public function add(PermissionRule $rule): void
    {
        foreach ($this->rules as $existing) {
            if ($existing->tool === $rule->tool && $existing->prefix === $rule->prefix && $existing->network === $rule->network) {
                return;
            }
        }

        $this->rules[] = $rule;
        if ($rule->persistent) {
            $this->store->add($this->workspaceRoot, $rule);
        }
    }

    public function revoke(int $index): void
    {
        $rule = $this->rules[$index] ?? null;
        if (null === $rule) {
            return;
        }

        unset($this->rules[$index]);
        $this->rules = array_values($this->rules);
        if ($rule->persistent) {
            $this->store->remove($this->workspaceRoot, $rule);
        }
    }

    /**
     * @param \Closure(PermissionRule): bool $matches
     */
    private function firstRule(\Closure $matches): ?PermissionRule
    {
        foreach ($this->rules as $rule) {
            if ($matches($rule)) {
                return $rule;
            }
        }

        return null;
    }
}

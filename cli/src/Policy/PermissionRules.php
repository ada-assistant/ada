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
        if (PermissionRule::isFileEdit($tool)) {
            return $this->firstRule(static fn (PermissionRule $rule): bool => PermissionRule::FS_WRITE === $rule->tool);
        }

        // never a move that replaces a file: the card of that one is always seen
        if (PermissionRule::FS_MOVE === $tool) {
            return true === ($arguments['overwrite'] ?? false) ? null : $this->firstRule(static fn (PermissionRule $rule): bool => PermissionRule::FS_MOVE === $rule->tool);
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
                && ($readOnly || \count($rule->prefix) > 1)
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
        if (\in_array($first, self::NEVER_REMEMBERED, true) || 1 === preg_match('#[/=]#', $first)) {
            return null;
        }

        $second = $words[1] ?? null;
        if (null !== $second && !str_starts_with($second, '-') && 1 !== preg_match('#[/.\\\\~$*?]#', $second)) {
            if (\in_array($second, self::NEVER_REMEMBERED_SECOND, true) || ('git' === $first && \in_array($second, self::NEVER_REMEMBERED_GIT, true))) {
                return null;
            }

            return [$first, $second];
        }

        return CommandClass::ReadOnly === $this->classifier->classify($command) ? [$first] : null;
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

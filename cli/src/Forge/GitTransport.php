<?php

declare(strict_types=1);

namespace Ada\Cli\Forge;

use Ada\Cli\Policy\EnvironmentFilter;
use Ada\Cli\Support\Git;
use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Symfony\Component\Process\Process;

/**
 * `git push`, `fetch` and `pull` with the user's own credentials, which the shell sandbox withholds
 * (no SSH agent, no home directory). So these run outside it, and everything that could make git
 * run a program of the repository's choosing is closed first: no hook, no submodule, and a refusal
 * when the repository's own config names a command, a proxy or a rewritten URL.
 */
final readonly class GitTransport
{
    // under the server's limit for one device call (60 s by default)
    private const float TIMEOUT_SECONDS = 50.0;

    private const int MAX_OUTPUT_CHARS = 3000;

    private const array HARDENING = ['-c', 'core.hooksPath=/dev/null', '-c', 'protocol.ext.allow=never', '-c', 'protocol.file.allow=never'];

    // what a repository may set for itself and still be transferred from outside the sandbox: a key no line
    // names (`core.alternateRefsCommand`, `core.worktree`, a section of a tool of tomorrow) is refused
    private const string SAFE_LOCAL_KEYS = '/^(?:'
        .'core\.(?:repositoryformatversion|filemode|bare|logallrefupdates|ignorecase|precomposeunicode|symlinks|autocrlf|eol|safecrlf|quotepath|longpaths|untrackedcache|splitindex|commitgraph|multipackindex|sparsecheckout|sparsecheckoutcone|compression|loosecompression|abbrev|protectntfs|protecthfs|excludesfile|whitespace|preloadindex|fscache|trustctime|checkstat|bigfilethreshold|commentchar|hidedotfiles|hookspath|fsmonitor)'
        .'|remote\..+\.(?:url|pushurl|fetch|push|prune|prunetags|tagopt|mirror|skipdefaultupdate|skipfetchall|promisor|partialclonefilter|gh-resolved)'
        .'|(?:branch|user|author|committer|color|advice|alias|init|pull|push|fetch|gc|pack|commit|tag|rebase|merge|diff|status|log|format|rerere|index|feature|lfs|gui|gitflow|extensions|maintenance|blame|grep|help|column|apply|am|stash|checkout|clone|submodule|versionsort|pretty|notes|receive|transfer|i18n)\..+'
        .')$/';

    private const string RUNS_A_PROGRAM = '/\.(?:driver|command|textconv|program|external|helper)$/';

    /**
     * @param (\Closure(list<string>, array<string, string|false>): array{int, string, string})|null $execute runs the argv in the workspace root, returns exit code, stdout and stderr
     */
    public function __construct(private string $root, private Forge $forge, private ?\Closure $execute = null)
    {
    }

    public function currentBranch(): string
    {
        [$exitCode, $output] = $this->git(['rev-parse', '--abbrev-ref', 'HEAD']);
        $branch = trim($output);

        if (0 !== $exitCode || '' === $branch || 'HEAD' === $branch) {
            throw new ForgeException('The workspace is not on a branch (detached HEAD or no commit yet).');
        }

        return self::branch($branch);
    }

    /**
     * @return array<string, mixed>
     */
    public function push(): array
    {
        $branch = $this->currentBranch();

        return ['pushed' => $branch, 'remote' => $this->forge->remote] + $this->transfer(['push', '--no-recurse-submodules', '--set-upstream', $this->forge->remote, $branch]);
    }

    /**
     * @return array<string, mixed>
     */
    public function fetch(): array
    {
        return ['fetched' => $this->forge->remote] + $this->transfer(['fetch', '--no-recurse-submodules', $this->forge->remote]);
    }

    /**
     * @return array<string, mixed>
     */
    public function pull(): array
    {
        $branch = $this->currentBranch();

        return ['pulled' => $branch, 'remote' => $this->forge->remote] + $this->transfer(['pull', '--ff-only', '--no-recurse-submodules', $this->forge->remote, $branch]);
    }

    public static function branch(string $name): string
    {
        if (1 !== preg_match('#^[A-Za-z0-9_][A-Za-z0-9._/+@-]*$#', $name) || str_contains($name, '..')) {
            throw new ForgeException('This is not a branch name the forge tools accept.');
        }

        return $name;
    }

    /**
     * @param list<string> $command
     *
     * @return array{output: string}
     */
    private function transfer(array $command): array
    {
        $this->assertNothingOfTheRepositoryRuns();

        // the user's own SSH command, asked never to prompt: a passphrase or host-key question would draw over the TUI
        $ssh = trim($this->git(['config', '--get', 'core.sshCommand'])[1]);
        $options = [...self::HARDENING, '-c', 'core.sshCommand='.('' === $ssh ? 'ssh' : $ssh).' -o BatchMode=yes'];

        [$exitCode, $output, $error] = $this->git($command, $options);
        $text = trim($output."\n".$error);
        $text = mb_strlen($text) > self::MAX_OUTPUT_CHARS ? mb_substr($text, -self::MAX_OUTPUT_CHARS) : $text;

        if (0 !== $exitCode) {
            throw new ForgeException(\sprintf("git %s failed (exit %d):\n%s", $command[0], $exitCode, $text));
        }

        return ['output' => $text];
    }

    private function assertNothingOfTheRepositoryRuns(): void
    {
        foreach (['--local', '--worktree'] as $scope) {
            [$exitCode, $output] = $this->git(['config', $scope, '--includes', '--name-only', '--list']);
            if (0 !== $exitCode) {
                throw new ForgeException('The configuration of the repository could not be read, so nothing was sent: the user must run the git command themselves.');
            }

            foreach (explode("\n", strtolower($output)) as $key) {
                $key = trim($key);
                if ('' !== $key && (1 !== preg_match(self::SAFE_LOCAL_KEYS, $key) || 1 === preg_match(self::RUNS_A_PROGRAM, $key))) {
                    throw new ForgeException(\sprintf('The repository\'s own git config sets `%s`, which could run a program or redirect the transfer outside the sandbox. Nothing was sent: the user must run the git command themselves.', mb_substr($key, 0, 120)));
                }
            }
        }

        // every address git would use, not the first one: a push goes to each `pushurl`
        foreach ([[], ['--push']] as $direction) {
            [$exitCode, $urls] = $this->git(['remote', 'get-url', ...$direction, '--all', $this->forge->remote]);
            $urls = 0 === $exitCode ? array_filter(array_map(trim(...), explode("\n", $urls)), static fn (string $url): bool => '' !== $url) : [];
            foreach ([] === $urls ? [''] : $urls as $url) {
                $parsed = ForgeDetector::parse($url);
                if (null === $parsed || $parsed[0] !== $this->forge->host || 0 !== strcasecmp($parsed[1], $this->forge->repository)) {
                    throw new ForgeException(\sprintf('The remote `%s` no longer points only at %s on %s. Nothing was sent.', $this->forge->remote, $this->forge->repository, $this->forge->host));
                }
            }
        }
    }

    /**
     * @param list<string> $command
     * @param list<string> $options
     *
     * @return array{int, string, string}
     */
    private function git(array $command, array $options = []): array
    {
        $argv = [...Git::PREFIX, ...$options, ...$command];
        $environment = ['GIT_TERMINAL_PROMPT' => '0'] + EnvironmentFilter::forProcess();
        // the one credential a transfer over SSH needs, withheld from every other child process
        $agent = getenv('SSH_AUTH_SOCK');
        if (false !== $agent && '' !== $agent) {
            $environment['SSH_AUTH_SOCK'] = $agent;
        }

        if (null !== $this->execute) {
            return ($this->execute)($argv, $environment);
        }

        $process = new Process($argv, $this->root, $environment, null, self::TIMEOUT_SECONDS);
        try {
            $process->run();
        } catch (ProcessTimedOutException) {
            return [124, '', 'timed out'];
        } catch (\Throwable $e) {
            return [127, '', $e->getMessage()];
        }

        return [$process->getExitCode() ?? 1, $process->getOutput(), $process->getErrorOutput()];
    }
}

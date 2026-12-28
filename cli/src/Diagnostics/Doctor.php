<?php

declare(strict_types=1);

namespace Ada\Cli\Diagnostics;

use Ada\Cli\Agent\WorkspaceContext;
use Ada\Cli\Auth\CredentialsResolver;
use Ada\Cli\Forge\ForgeDetector;
use Ada\Cli\Policy\PolicyConfig;
use Ada\Cli\Policy\PolicyException;
use Ada\Cli\Sandbox\SandboxFactory;
use Ada\Cli\Support\Git;
use Ada\Cli\Support\XdgPaths;
use Ada\Cli\Tool\Shell\ProcessGroup;
use Ada\Cli\Tool\Trash;
use Ada\Cli\Update\Runtime;
use Ada\Cli\Version;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\Process\ExecutableFinder;

/**
 * The checks behind `ada --doctor` (the release smoke test, and a plain diagnostic for a user
 * reporting a bug) and `/doctor`: the extensions the CLI depends on, writable config/state
 * directories, whether `stty` is reachable (Symfony Tui shells out to it for raw mode — its absence
 * silently degrades the TUI into a ~99%-CPU spin), and the workspace a bare `ada` would open here.
 */
final readonly class Doctor
{
    private const array REQUIRED_EXTENSIONS = ['sodium', 'fileinfo', 'mbstring', 'json'];

    public function __construct(private CredentialsResolver $credentialsResolver)
    {
    }

    public function report(): DoctorReport
    {
        $checks = [];
        foreach (self::REQUIRED_EXTENSIONS as $extension) {
            $checks[] = ['label' => \sprintf('ext-%s loaded', $extension), 'healthy' => \extension_loaded($extension)];
        }

        $checks[] = ['label' => 'stty is on PATH (needed by the interactive TUI)', 'healthy' => null !== (new ExecutableFinder())->find('stty')];
        $checks[] = ['label' => \sprintf('config directory is writable (%s)', XdgPaths::configDir()), 'healthy' => $this->canWrite(XdgPaths::configDir())];
        $checks[] = ['label' => \sprintf('state directory is writable (%s)', XdgPaths::stateDir()), 'healthy' => $this->canWrite(XdgPaths::stateDir())];
        $checks[] = ['label' => \sprintf('policy.json is valid or absent (%s/policy.json)', XdgPaths::configDir()), 'healthy' => $this->policyIsReadable()];
        $checks[] = ['label' => 'stdout is a TTY (the TUI needs one; `ada -p` does not)', 'healthy' => stream_isatty(\STDOUT)];

        $credentials = $this->credentialsResolver->resolve();
        $notes = [
            \sprintf('PHP %s (%s).', \PHP_VERSION, Runtime::detect()->value),
            null !== $credentials && '' !== $credentials->token
                ? \sprintf('Logged in to %s as device "%s".', $credentials->server, $credentials->slug)
                : 'Not logged in — run `ada` and type /login to connect this device.',
            \sprintf('Workspace root here: %s', getcwd() ?: '?'),
            null !== Trash::detect((string) getenv('HOME'), \PHP_OS_FAMILY, false === getenv('XDG_DATA_HOME') ? null : getenv('XDG_DATA_HOME'))
                ? 'Trash: available (fs_delete sends files there; /undo brings them back).'
                : 'Trash: unavailable here — fs_delete only works with permanent=true (on macOS the terminal may need Full Disk Access).',
            \sprintf('Personal instructions: %s (%s).', WorkspaceContext::personalInstructionsPath(), is_file(WorkspaceContext::personalInstructionsPath()) ? 'present' : 'absent'),
            null !== ($sandbox = SandboxFactory::detect())
                ? \sprintf('Shell sandbox: %s.', $sandbox->name())
                : 'Shell sandbox: none available (macOS sandbox-exec, Linux bubblewrap) — the shell tool stays off unless `ada --no-sandbox`.',
            ProcessGroup::detect()->isAvailable()
                ? 'Process groups: available (a stopped command takes its children along).'
                : 'Process groups: neither `setsid` nor `perl` found — a stopped command leaves the children it started running.',
            null !== ($forge = ForgeDetector::detect(Git::runner(getcwd() ?: '.', 2.0)))
                ? \sprintf('Remote repository: %s, through `%s` (forge_read, forge_write).', $forge->describe(), $forge->type->binary())
                : 'Remote repository: none detected here — the forge tools need a GitHub or GitLab remote and `gh` or `glab` on the PATH.',
        ];

        return new DoctorReport(\sprintf('ada doctor — %s', Version::TAG), $checks, $notes);
    }

    /**
     * @return bool whether every check passed
     */
    public function printTo(SymfonyStyle $io): bool
    {
        $report = $this->report();
        $report->printTo($io);

        return $report->isHealthy();
    }

    private function policyIsReadable(): bool
    {
        try {
            PolicyConfig::load();
        } catch (PolicyException) {
            return false;
        }

        return true;
    }

    private function canWrite(string $dir): bool
    {
        if (!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir)) {
            return false;
        }

        return is_writable($dir);
    }
}

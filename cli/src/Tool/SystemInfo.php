<?php

declare(strict_types=1);

namespace Ada\Cli\Tool;

use Ada\Cli\Policy\Workspace;
use Ada\Cli\Version;
use Symfony\Component\Process\ExecutableFinder;

/**
 * `system_info` — read-only, and deliberately thin: OS/arch/shell/workspace/CLI version and
 * whether `git`/`rg` are on the `PATH`, never the full username nor the environment — a model has no legitimate need for either, and both are exactly what an attacker probing
 * the machine through a manipulated turn would ask for first.
 */
final class SystemInfo implements LocalToolInterface
{
    public function __construct(
        private readonly Workspace $workspace,
        private readonly ExecutableFinder $executableFinder = new ExecutableFinder(),
    ) {
    }

    public function name(): string
    {
        return 'system_info';
    }

    public function title(): string
    {
        return 'System information';
    }

    public function description(): string
    {
        return 'Reports the local OS, architecture, shell and workspace root.';
    }

    public function readOnly(): bool
    {
        return true;
    }

    public function inputSchema(): array
    {
        return ['type' => 'object', 'properties' => new \stdClass()];
    }

    public function call(array $arguments): string
    {
        return ToolOutput::encode([
            'os' => \PHP_OS_FAMILY,
            'arch' => php_uname('m'),
            'shell' => basename((string) (getenv('SHELL') ?: 'unknown')),
            'workspace_root' => $this->workspace->base,
            'read_only' => $this->workspace->readOnly,
            'cli_version' => Version::TAG,
            'git_available' => null !== $this->executableFinder->find('git'),
            'ripgrep_available' => null !== $this->executableFinder->find('rg'),
        ]);
    }
}

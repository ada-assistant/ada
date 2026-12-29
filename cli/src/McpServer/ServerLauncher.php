<?php

declare(strict_types=1);

namespace Ada\Cli\McpServer;

use Ada\Cli\Policy\EnvironmentFilter;
use Ada\Cli\Policy\PathGuard;
use Ada\Cli\Sandbox\PackageCaches;
use Ada\Cli\Sandbox\Sandbox;
use Ada\Cli\Tool\Shell\ProcessGroup;
use Ada\Cli\Tool\ShellRun;
use Symfony\Component\Process\Process;

/**
 * Starts a server the way a command of the assistant runs: in the OS sandbox (writes confined to the
 * workspace, the home directory hidden, the network closed unless its entry opened it), in a process
 * group of its own, with the filtered environment plus what its entry declares.
 */
final class ServerLauncher
{
    /** @var list<string> */
    private array $temporary = [];

    public function __construct(
        private readonly PathGuard $pathGuard,
        private readonly Sandbox $sandbox,
        private readonly ProcessGroup $group,
        private readonly ?PackageCaches $caches = null,
    ) {
    }

    public function __destruct()
    {
        foreach ($this->temporary as $directory) {
            ShellRun::removeDirectory($directory);
        }
    }

    public function __invoke(ServerConfig $config): StdioClient
    {
        $tmp = sys_get_temp_dir().'/ada-mcp-'.bin2hex(random_bytes(8));
        if (!mkdir($tmp, 0o700) && !is_dir($tmp)) {
            throw new McpException('Cannot create a temporary directory for the server.');
        }
        $tmp = realpath($tmp) ?: $tmp;
        $this->temporary[] = $tmp;

        $cache = $this->caches?->ensure();
        $argv = $this->group->wrap($this->sandbox->wrap('exec '.$config->commandLine(), $this->pathGuard->root(), $tmp, $config->network, $this->pathGuard->denyList(), $cache));
        $environment = ['TMPDIR' => $tmp] + $config->environment + (null === $cache ? [] : PackageCaches::environment($cache)) + EnvironmentFilter::forProcess();
        $group = $this->group;

        return new StdioClient(
            new Process($argv, $this->pathGuard->base(), $environment, null, null),
            static function (Process $process) use ($group): void {
                $group->terminate($process, $process->getPid(), 1.0);
            },
        );
    }
}

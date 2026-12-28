<?php

declare(strict_types=1);

namespace Ada\Cli\Sandbox;

use Ada\Cli\Policy\DenyList;

/**
 * Confines the process `shell_run` starts: writes only under the workspace root and a private
 * temporary directory, no read access to the home directory beyond the workspace, no network
 * unless the approved call asked for it.
 */
interface Sandbox
{
    /**
     * Read-only exceptions inside the otherwise hidden home directory: version managers and
     * toolchains, so `node`, `php`, `cargo`… installed there still run. Never a credential folder.
     */
    public const array HOME_TOOLCHAIN_DIRECTORIES = ['.nvm', '.volta', '.asdf', '.rbenv', '.pyenv', '.rustup', '.cargo/bin', '.bun', '.local/bin', '.docker/cli-plugins', '.config/git/config', '.config/git/ignore', '.config/git/attributes'];

    public function name(): string;

    /**
     * The argv that runs `$command` through `/bin/sh -c` inside the sandbox. `$root` and `$tmp` are
     * real paths (symlinks resolved); what `$denyList` denies stays unreadable and unwritable to
     * the command, as it is to the file tools.
     *
     * @return non-empty-list<string>
     *
     * `$cache`, when given, is one more place the command may read and write: the package managers'
     * downloads (PackageCaches). A read-only session has none.
     *
     * @throws SandboxException when the deny list cannot be enforced
     */
    public function wrap(string $command, string $root, string $tmp, bool $network, DenyList $denyList, ?string $cache = null): array;
}

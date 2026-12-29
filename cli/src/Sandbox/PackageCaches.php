<?php

declare(strict_types=1);

namespace Ada\Cli\Sandbox;

use Ada\Cli\Support\XdgPaths;

/**
 * Where the package managers keep their downloads when they run in the sandbox. Their own caches
 * sit in the home directory, which a sandboxed command can neither read nor write: an install
 * then fails before it starts. They are pointed here instead — one directory per workspace, so that
 * what one project's command leaves behind is never read by another's.
 */
final readonly class PackageCaches
{
    /** each manager's variable, and its directory under the cache */
    private const array VARIABLES = [
        'npm_config_cache' => 'npm',
        'YARN_CACHE_FOLDER' => 'yarn',
        'BUN_INSTALL_CACHE_DIR' => 'bun',
        'COMPOSER_HOME' => 'composer',
        'COMPOSER_CACHE_DIR' => 'composer/cache',
        'PIP_CACHE_DIR' => 'pip',
        'UV_CACHE_DIR' => 'uv',
        'GOMODCACHE' => 'go/mod',
        'GOCACHE' => 'go/build',
        'CARGO_HOME' => 'cargo',
        'GRADLE_USER_HOME' => 'gradle',
    ];

    public function __construct(public string $directory)
    {
    }

    public static function forWorkspace(string $root, ?string $base = null): self
    {
        return new self(($base ?? XdgPaths::cacheDir()).'/packages/'.substr(hash('sha256', $root), 0, 16));
    }

    /**
     * The directory, created for the user alone; null when it cannot be: the commands then run as
     * they did, with the managers' own caches out of reach.
     */
    public function ensure(): ?string
    {
        if (!is_dir($this->directory) && !@mkdir($this->directory, 0o700, true) && !is_dir($this->directory)) {
            return null;
        }

        // a command it served may have swapped it for a link: what it points at would be opened to the next one
        $parent = realpath(\dirname($this->directory));
        $real = realpath($this->directory);
        if (is_link($this->directory) || false === $parent || $real !== $parent.'/'.basename($this->directory)) {
            return null;
        }

        return \function_exists('posix_geteuid') && fileowner($real) !== posix_geteuid() ? null : $real;
    }

    /**
     * @return array<string, string>
     */
    public static function environment(string $directory): array
    {
        return array_map(static fn (string $name): string => $directory.'/'.$name, self::VARIABLES);
    }
}

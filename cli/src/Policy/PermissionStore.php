<?php

declare(strict_types=1);

namespace Ada\Cli\Policy;

use Ada\Cli\Support\StateFile;
use Ada\Cli\Support\XdgPaths;

/**
 * The "don't ask again" rules kept between runs, per workspace, in the user's own state directory
 * (0600) — never inside the project, so a cloned repository cannot grant itself anything. A
 * missing, unreadable or malformed file is an empty store, said once through loadError().
 */
final class PermissionStore
{
    private ?string $loadError = null;

    public function __construct(private readonly ?string $path)
    {
    }

    public static function default(): self
    {
        return new self(XdgPaths::stateDir().'/permissions.json');
    }

    public function loadError(): ?string
    {
        return $this->loadError;
    }

    /**
     * @return list<PermissionRule>
     */
    public function load(string $workspaceRoot): array
    {
        $workspaces = $this->read();
        $rules = [];
        foreach (\is_array($workspaces[$workspaceRoot] ?? null) ? $workspaces[$workspaceRoot] : [] as $entry) {
            $rule = \is_array($entry) ? PermissionRule::fromArray($entry) : null;
            if (null !== $rule) {
                $rules[] = $rule;
            }
        }

        return $rules;
    }

    /**
     * Re-reads the file under a lock and applies this one rule only, so another ada's rule — in this
     * workspace or another — is never lost.
     */
    public function add(string $workspaceRoot, PermissionRule $rule): void
    {
        $this->update($workspaceRoot, static function (array $entries) use ($rule): array {
            foreach ($entries as $entry) {
                if ($entry === $rule->toArray()) {
                    return $entries;
                }
            }
            $entries[] = $rule->toArray();

            return $entries;
        });
    }

    public function remove(string $workspaceRoot, PermissionRule $rule): void
    {
        $this->update($workspaceRoot, static fn (array $entries): array => array_values(array_filter(
            $entries,
            static fn (mixed $entry): bool => $entry !== $rule->toArray(),
        )));
    }

    /**
     * @param \Closure(list<mixed>): list<mixed> $change
     */
    private function update(string $workspaceRoot, \Closure $change): void
    {
        if (null === $this->path) {
            return;
        }

        StateFile::locked($this->path, function () use ($workspaceRoot, $change): void {
            $workspaces = $this->read();
            $current = \is_array($workspaces[$workspaceRoot] ?? null) ? array_values($workspaces[$workspaceRoot]) : [];
            $entries = $change($current);
            if ([] === $entries) {
                unset($workspaces[$workspaceRoot]);
            } else {
                $workspaces[$workspaceRoot] = $entries;
            }

            StateFile::write($this->path, json_encode($workspaces, \JSON_PRETTY_PRINT | \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE | \JSON_THROW_ON_ERROR)."\n");
        });
    }

    /**
     * @return array<string, mixed>
     */
    private function read(): array
    {
        if (null === $this->path || !is_file($this->path)) {
            return [];
        }

        $contents = @file_get_contents($this->path);
        $data = false === $contents ? null : json_decode($contents, true);
        if (!\is_array($data)) {
            $this->loadError = \sprintf('%s is not valid JSON: remembered permissions are ignored until it is fixed or deleted.', $this->path);

            return [];
        }

        return $data;
    }
}

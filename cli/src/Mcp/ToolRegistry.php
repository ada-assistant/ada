<?php

declare(strict_types=1);

namespace Ada\Cli\Mcp;

use Ada\Cli\Tool\LocalToolInterface;

/**
 * The set of tools this process exposes. `--read-only` filters at construction
 * time, not at call time: an excluded tool never appears in `toAnnouncement()`, so it is never
 * even in the schema `POST /api/cli/session` sends the server — the model cannot see it, let
 * alone call it.
 */
final class ToolRegistry
{
    /** @var array<string, LocalToolInterface> */
    private array $tools = [];

    /**
     * @param list<LocalToolInterface> $tools
     */
    public function __construct(array $tools, private readonly bool $readOnlyMode = false)
    {
        foreach ($tools as $tool) {
            if ($this->readOnlyMode && !$tool->readOnly()) {
                continue;
            }

            $this->tools[$tool->name()] = $tool;
        }
    }

    public function isReadOnlyMode(): bool
    {
        return $this->readOnlyMode;
    }

    public function find(string $name): ?LocalToolInterface
    {
        return $this->tools[$name] ?? null;
    }

    /**
     * The server qualifies a device tool as `device_<slug>_<tool>` in its approval requests but
     * replays the call under the bare name: the ledger and the card must speak the bare one.
     */
    public function localName(string $qualifiedName): string
    {
        if (isset($this->tools[$qualifiedName]) || !str_starts_with($qualifiedName, 'device_')) {
            return $qualifiedName;
        }

        $match = $qualifiedName;
        foreach (array_keys($this->tools) as $name) {
            if (str_ends_with($qualifiedName, '_'.$name) && (!isset($this->tools[$match]) || \strlen($name) > \strlen($match))) {
                $match = $name;
            }
        }

        return $match;
    }

    /**
     * @return list<LocalToolInterface>
     */
    public function all(): array
    {
        return array_values($this->tools);
    }

    /**
     * The exact shape `POST /api/cli/session` expects (App\Dto\CliSessionAnnounceRequest) and
     * `tools/list` answers with — camelCase `inputSchema`, `annotations.readOnlyHint`.
     *
     * @return list<array{name: string, title: ?string, description: string, inputSchema: array<string, mixed>, annotations: array{readOnlyHint: bool}}>
     */
    public function toAnnouncement(): array
    {
        return array_map(
            static fn (LocalToolInterface $tool): array => [
                'name' => $tool->name(),
                'title' => $tool->title(),
                'description' => $tool->description(),
                'inputSchema' => $tool->inputSchema(),
                'annotations' => ['readOnlyHint' => $tool->readOnly()],
            ],
            $this->all(),
        );
    }
}

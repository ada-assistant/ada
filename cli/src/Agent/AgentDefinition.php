<?php

declare(strict_types=1);

namespace Ada\Cli\Agent;

use Ada\Cli\Forge\Forge;
use Ada\Cli\Policy\PathGuard;
use Ada\Cli\Support\Clock;
use Ada\Cli\Support\Git;
use Ada\Cli\Support\SystemClock;

/**
 * What the CLI owns of the agent: the system prompt and the workspace notes the model starts from.
 */
final readonly class AgentDefinition
{
    public function __construct(
        public string $prompt,
        public ?string $context = null,
        public bool $repository = true,
        // the shorter prompt a tier with the small profile reads instead: the server knows the tier, the CLI does not
        public ?string $compactPrompt = null,
    ) {
    }

    /**
     * @param (\Closure(list<string>): ?string)|null $run   command runner for the session snapshot, the real one by default
     * @param 'sandboxed'|'unconfined'|null          $shell see SystemPrompt::for()
     */
    public static function forWorkspace(PathGuard $pathGuard, Clock $clock = new SystemClock(), ?string $personalPath = null, ?\Closure $run = null, bool $interactive = true, bool $readOnly = false, ?Forge $forge = null, bool $forgeWrites = true, ?string $shell = 'sandboxed'): self
    {
        $session = SessionContext::gather($pathGuard, $clock, $run, $forge);
        $notes = WorkspaceContext::read($pathGuard, $personalPath, $clock);
        // chosen once, when the conversation starts: the prompt is frozen for it, so the cache prefix stays stable
        $repository = Git::isWorkTree($run ?? Git::runner($pathGuard->base(), 2.0), $pathGuard->base());

        $remote = null === $forge ? null : ($forgeWrites ? 'write' : 'read');

        return new self(
            SystemPrompt::for($pathGuard->base(), $interactive, $readOnly, $repository, remote: $remote, shell: $shell),
            self::join($session, $notes->full()),
            $repository,
            SystemPrompt::for($pathGuard->base(), $interactive, $readOnly, $repository, compact: true, remote: $remote, shell: $shell),
        );
    }

    private static function join(string $session, ?string $notes): string
    {
        return null === $notes ? $session : $session."\n\n".$notes;
    }
}

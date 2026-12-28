<?php

declare(strict_types=1);

namespace Ada\Cli\Tool\Shell;

/**
 * What a command running in the foreground consults while it waits: nothing else of the process
 * runs meanwhile, so this is where the session keeps its heartbeat going and where a pressed Esc
 * or a received signal is noticed. A watcher asks for the stop; the command ends itself.
 */
final class Interruption
{
    /** @var list<\Closure(): void> */
    private array $watchers = [];
    private bool $requested = false;

    /**
     * @param \Closure(): void $watcher called at every poll of a running command: it must return at once
     */
    public function whileWaiting(\Closure $watcher): void
    {
        $this->watchers[] = $watcher;
    }

    public function request(): void
    {
        $this->requested = true;
    }

    /**
     * @return bool true when the running command must stop
     */
    public function poll(): bool
    {
        foreach ($this->watchers as $watcher) {
            $watcher();
        }

        return $this->requested;
    }

    // whether a stop was asked for since the last call: the caller acts on it once
    public function consume(): bool
    {
        [$requested, $this->requested] = [$this->requested, false];

        return $requested;
    }
}

<?php

declare(strict_types=1);

namespace Ada\Cli\Support;

/**
 * One interactive `ada` per device, for a server that predates device sessions only: there every
 * `tools/call` reaches every process. An advisory `flock()` on a fixed file in the state directory.
 */
final class SingleInstanceLock
{
    /** @var resource|null */
    private $handle;

    private bool $openFailed = false;

    public function __construct(private readonly string $path)
    {
    }

    public static function default(): self
    {
        return new self(XdgPaths::stateDir().'/ada.lock');
    }

    /**
     * @param bool $force when the lock file itself cannot be opened (permissions, a read-only
     *                    filesystem, a directory planted at that path), proceed anyway instead of
     *                    refusing to start — an explicit opt-in, since the whole point of this
     *                    lock (see the class docblock) is that two interactive sessions racing the
     *                    same device's RPC mailbox corrupts whichever turn is in flight; a lock
     *                    file this process cannot even open is not a reason to wave that through
     *                    silently
     *
     * @return bool false when another instance already holds the lock, or the lock file could not
     *              be opened and $force was not passed — see openFailed() to tell the two apart
     */
    public function acquire(bool $force = false): bool
    {
        $dir = \dirname($this->path);
        if (!is_dir($dir)) {
            @mkdir($dir, 0700, true);
        }

        $handle = @fopen($this->path, 'c');
        if (false === $handle) {
            $this->openFailed = true;

            return $force;
        }

        if (!flock($handle, \LOCK_EX | \LOCK_NB)) {
            fclose($handle);

            return false;
        }

        $this->handle = $handle;

        return true;
    }

    /**
     * The check the TUI runs once a server turns out to predate sessions: null when this process may go on
     * (the first time takes the lock, later calls — a /login again — find it already held), else why not.
     *
     * @return \Closure(): ?string
     */
    public function asGuard(bool $force): \Closure
    {
        $held = false;

        return function () use ($force, &$held): ?string {
            if ($held) {
                return null;
            }
            if ($this->acquire($force)) {
                $held = true;

                return null;
            }

            return $this->openFailed
                ? 'Could not open the instance lock file — refusing to start without it. Pass --force to start anyway.'
                : 'This server cannot run several ada at once and another one is already open on this device. Update the server, or close the other one.';
        };
    }

    /**
     * Whether the last acquire() call failed because the lock file itself could not be opened,
     * as opposed to another instance genuinely holding it — the caller uses this to print a
     * different message (and to know that --force is the relevant escape hatch).
     */
    public function openFailed(): bool
    {
        return $this->openFailed;
    }

    public function release(): void
    {
        if (null !== $this->handle) {
            flock($this->handle, \LOCK_UN);
            fclose($this->handle);
            $this->handle = null;
        }
    }
}

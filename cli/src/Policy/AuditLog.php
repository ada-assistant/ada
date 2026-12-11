<?php

declare(strict_types=1);

namespace Ada\Cli\Policy;

use Ada\Cli\Config\Settings;
use Ada\Cli\Support\XdgPaths;

/**
 * `~/.local/state/ada/audit.jsonl` — one line per tool call received, never file *content*: a `fs_read`/`fs_write`'s bytes or a `shell_run`'s stdout never reach this file, only
 * the call's own shape. `$descriptor` (the resolved path for a filesystem tool, the command line
 * for `shell_run`) is the one exception, logged in clear alongside `args_hash` — without it, an
 * incident review can prove "three shell_run calls happened" and nothing about what they ran,
 * which defeats the forensic point of keeping this file at all. `args_hash` still lets a whole
 * call be matched back to `ApprovalLedger::fingerprint()`'s own value for calls this doesn't
 * cover (a future argument shape with no obvious descriptor). Simple size-based rotation to a
 * single `.1` sibling; this is a local, best-effort trail for the user to inspect, not a durable
 * compliance log.
 */
final readonly class AuditLog
{
    private const int MAX_BYTES = 2_000_000;

    public function __construct(
        private string $path,
        private ?Settings $settings = null,
    ) {
    }

    public static function default(?Settings $settings = null): self
    {
        return new self(XdgPaths::stateDir().'/audit.jsonl', $settings);
    }

    public function record(string $conversationUuid, string $tool, string $argumentsHash, AuditDecision $decision, float $durationMs, ?string $descriptor = null, ?string $session = null): void
    {
        if (false === ($this->settings?->auditLogEnabled() ?? true)) {
            return;
        }

        $dir = \dirname($this->path);
        if (!is_dir($dir)) {
            @mkdir($dir, 0700, true);
        }

        $this->rotateIfNeeded();

        $line = json_encode([
            'ts' => (new \DateTimeImmutable())->format(\DATE_ATOM),
            'conversation' => $conversationUuid,
            // which ada process took the call, when several share the device: the first 8 characters of its id
            ...(null === $session ? [] : ['session' => substr($session, 0, 8)]),
            'tool' => $tool,
            'target' => $descriptor,
            'args_hash' => $argumentsHash,
            'decision' => $decision->value,
            'duration_ms' => round($durationMs, 1),
        ], \JSON_THROW_ON_ERROR);

        file_put_contents($this->path, $line.\PHP_EOL, \FILE_APPEND | \LOCK_EX);
        // file_put_contents() creates the file under the process umask (often 0644) — this is a
        // local trail of what a human approved, and 0600 is what the containing directory's own
        // 0700 was already meant to imply
        @chmod($this->path, 0600);
    }

    private function rotateIfNeeded(): void
    {
        if (is_file($this->path) && filesize($this->path) > self::MAX_BYTES) {
            @rename($this->path, $this->path.'.1');
        }
    }
}

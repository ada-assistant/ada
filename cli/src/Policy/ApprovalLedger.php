<?php

declare(strict_types=1);

namespace Ada\Cli\Policy;

/**
 * The CLI's own record of what a human actually approved — never trusts the
 * server to have enforced this correctly. A `tools/call` for a non-read-only tool must find a
 * matching entry here (same conversation, same tool, same argument fingerprint) or it is refused
 * locally, even if the server already approved it. `remember` entries survive `consume()`
 * (sticky for the conversation); a one-shot entry is consumed on first match. Purely in-memory —
 * scoped to one running `ada` process, which is exactly the lifetime an approval should have.
 */
final class ApprovalLedger
{
    private const int DEFAULT_TTL_SECONDS = 600;

    /**
     * @var list<array{conversation: string, tool: string, hash: string, remember: bool, expiresAt: int}>
     */
    private array $entries = [];

    public function __construct(private readonly int $ttlSeconds = self::DEFAULT_TTL_SECONDS)
    {
    }

    /**
     * @param array<string, mixed> $arguments
     */
    public function record(string $conversationUuid, string $toolName, array $arguments, bool $remember): void
    {
        $this->entries[] = [
            'conversation' => $conversationUuid,
            'tool' => $toolName,
            'hash' => self::fingerprint($arguments),
            'remember' => $remember,
            'expiresAt' => time() + $this->ttlSeconds,
        ];
    }

    /**
     * @param array<string, mixed> $arguments
     */
    public function consume(string $conversationUuid, string $toolName, array $arguments): bool
    {
        $hash = self::fingerprint($arguments);
        $now = time();

        foreach ($this->entries as $index => $entry) {
            if ($entry['conversation'] !== $conversationUuid || $entry['tool'] !== $toolName || $entry['hash'] !== $hash) {
                continue;
            }

            if (!$entry['remember']) {
                unset($this->entries[$index]);

                return $entry['expiresAt'] >= $now;
            }

            return true;
        }

        return false;
    }

    /**
     * @param array<string, mixed> $arguments
     */
    public static function fingerprint(array $arguments): string
    {
        $canonical = $arguments;
        self::sortRecursively($canonical);

        return hash('sha256', json_encode($canonical, \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE | \JSON_THROW_ON_ERROR));
    }

    /**
     * @param array<array-key, mixed> $value
     */
    private static function sortRecursively(array &$value): void
    {
        ksort($value);
        foreach ($value as &$item) {
            if (\is_array($item)) {
                self::sortRecursively($item);
            }
        }
    }
}

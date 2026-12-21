<?php

declare(strict_types=1);

/*
 * This file is part of the Ada application.
 *
 * (c) Loïc Sapone <loic@sapone.fr>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace App\Health;

/**
 * What a worker, a gateway or a recurring job last wrote about itself. Alive means it beat recently, or it has been
 * inside one handler for less than a redelivery timeout: without --concurrency a worker does not turn its loop
 * while a handler runs, and a memory maintenance lasts minutes.
 */
final readonly class HeartbeatRow
{
    public const int BEAT_TTL = 90;
    public const int BUSY_TTL = 1200;

    public function __construct(
        public string $name,
        public \DateTimeImmutable $beatAt,
        public ?\DateTimeImmutable $busySince,
        public ?\DateTimeImmutable $failedAt,
    ) {
    }

    public function isAlive(\DateTimeImmutable $now): bool
    {
        if ($now->getTimestamp() - $this->beatAt->getTimestamp() < self::BEAT_TTL) {
            return true;
        }

        return null !== $this->busySince && $now->getTimestamp() - $this->busySince->getTimestamp() < self::BUSY_TTL;
    }

    /** @return array{kind: string, host: string, detail: string}|null null for a row that is no worker or gateway */
    public function parts(): ?array
    {
        $parts = explode(':', $this->name, 3);

        return 3 === \count($parts) && \in_array($parts[0], ['worker', 'gateway'], true)
            ? ['kind' => $parts[0], 'host' => $parts[1], 'detail' => $parts[2]]
            : null;
    }
}

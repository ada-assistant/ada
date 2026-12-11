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

namespace App\Entity\Trait;

use Doctrine\ORM\Mapping as ORM;

/** last read of a user-supplied calendar, feed or MCP connector URL, written through the repository's persistSyncState() */
trait SyncStateTrait
{
    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $lastCheckedAt = null;

    #[ORM\Column(length: 255, nullable: true)]
    private ?string $lastError = null;

    #[ORM\Column(nullable: true)]
    private ?int $itemCount = null;

    public function getLastCheckedAt(): ?\DateTimeImmutable
    {
        return $this->lastCheckedAt;
    }

    public function getLastError(): ?string
    {
        return $this->lastError;
    }

    public function getItemCount(): ?int
    {
        return $this->itemCount;
    }

    public function recordSync(\DateTimeImmutable $at, ?string $error, ?int $itemCount): static
    {
        $this->lastCheckedAt = $at;
        $this->lastError = $error;
        $this->itemCount = $itemCount ?? $this->itemCount;

        return $this;
    }
}

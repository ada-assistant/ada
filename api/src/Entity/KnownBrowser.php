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

namespace App\Entity;

use App\Repository\KnownBrowserRepository;
use Doctrine\ORM\Mapping as ORM;

/**
 * A browser an account has signed in from, told apart by the hash of its `ada_browser` cookie. Rows are
 * written by the repository's own queries; the mapping is the schema's.
 */
#[ORM\Entity(repositoryClass: KnownBrowserRepository::class)]
#[ORM\UniqueConstraint(columns: ['owner_id', 'token_hash'])]
#[ORM\Index(columns: ['last_seen_at'])]
class KnownBrowser
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    // @phpstan-ignore-next-line property.unusedType (int is assigned by Doctrine via reflection)
    private ?int $id = null;

    public function __construct(
        #[ORM\ManyToOne(targetEntity: User::class)]
        #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
        private User $owner,
        #[ORM\Column(length: 64)]
        private string $tokenHash,
        #[ORM\Column]
        private \DateTimeImmutable $firstSeenAt,
        #[ORM\Column]
        private \DateTimeImmutable $lastSeenAt,
        #[ORM\Column(length: 255, nullable: true)]
        private ?string $userAgent = null,
    ) {
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getOwner(): User
    {
        return $this->owner;
    }

    public function getTokenHash(): string
    {
        return $this->tokenHash;
    }

    public function getFirstSeenAt(): \DateTimeImmutable
    {
        return $this->firstSeenAt;
    }

    public function getLastSeenAt(): \DateTimeImmutable
    {
        return $this->lastSeenAt;
    }

    public function getUserAgent(): ?string
    {
        return $this->userAgent;
    }
}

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

use App\Enum\ArchiveReason;
use App\Enum\PrivacyLevel;
use App\Repository\MemoryFactArchiveRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * A fact the machine took out of a theme (a duplicate, a merge), kept for a while so that a wrong
 * decision can be undone. Nothing reads it to build a prompt or to answer memory_read: it exists for
 * the owner and for the maintenance, and is purged after `advanced.memory.archive_days`. A fact the
 * user deletes does not come here.
 */
#[ORM\Entity(repositoryClass: MemoryFactArchiveRepository::class)]
#[ORM\Index(columns: ['owner_id', 'archived_at'])]
#[ORM\Index(columns: ['owner_id', 'theme_name'])]
class MemoryFactArchive implements OwnedInterface
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne(targetEntity: User::class)]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private ?User $owner = null;

    // the name, not a relation: the theme may be renamed or gone by the time the fact is restored
    #[ORM\Column(length: 100)]
    private string $themeName;

    #[ORM\Column(type: Types::TEXT)]
    private string $content;

    #[ORM\Column(length: 10, enumType: PrivacyLevel::class, options: ['default' => 'private'])]
    private PrivacyLevel $privacy;

    #[ORM\Column(type: Types::DATE_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $observedAt;

    #[ORM\Column(length: 12, enumType: ArchiveReason::class)]
    private ArchiveReason $reason;

    // the text of the fact that took its place, to show the user why it left
    #[ORM\Column(type: Types::TEXT, nullable: true)]
    private ?string $replacedBy;

    #[ORM\Column]
    private \DateTimeImmutable $archivedAt;

    public function __construct(User $owner, string $themeName, string $content, PrivacyLevel $privacy, ?\DateTimeImmutable $observedAt, ArchiveReason $reason, ?string $replacedBy)
    {
        $this->owner = $owner;
        $this->themeName = $themeName;
        $this->content = $content;
        $this->privacy = $privacy;
        $this->observedAt = $observedAt;
        $this->reason = $reason;
        $this->replacedBy = $replacedBy;
        $this->archivedAt = new \DateTimeImmutable();
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    /** App\Security\Voter\OwnerVoter checks this directly */
    public function getOwner(): ?User
    {
        return $this->owner;
    }

    public function getThemeName(): string
    {
        return $this->themeName;
    }

    public function getContent(): string
    {
        return $this->content;
    }

    public function getPrivacy(): PrivacyLevel
    {
        return $this->privacy;
    }

    public function getObservedAt(): ?\DateTimeImmutable
    {
        return $this->observedAt;
    }

    public function getReason(): ArchiveReason
    {
        return $this->reason;
    }

    public function getReplacedBy(): ?string
    {
        return $this->replacedBy;
    }

    public function getArchivedAt(): \DateTimeImmutable
    {
        return $this->archivedAt;
    }
}

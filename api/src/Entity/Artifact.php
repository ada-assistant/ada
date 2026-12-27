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

use App\Enum\ArtifactAuthor;
use App\Enum\ArtifactType;
use App\Enum\PrivacyLevel;
use App\Repository\ArtifactRepository;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Uid\Uuid;

/**
 * Something the assistant made that keeps living: a document, a deck, a page, a visual. It belongs to its
 * owner, not to the conversation it was born in, and every change is a new ArtifactVersion.
 */
#[ORM\Entity(repositoryClass: ArtifactRepository::class)]
#[ORM\Index(columns: ['owner_id', 'updated_at'])]
#[ORM\Index(columns: ['conversation_id'])]
class Artifact implements OwnedInterface
{
    public const int MAX_TITLE_LENGTH = 120;

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\Column(type: UuidType::NAME, unique: true)]
    private Uuid $uuid;

    #[ORM\ManyToOne(targetEntity: User::class)]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private User $owner;

    // where it was made; the artifact outlives it
    #[ORM\ManyToOne(targetEntity: Conversation::class)]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?Conversation $conversation;

    #[ORM\ManyToOne(targetEntity: Project::class)]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?Project $project;

    #[ORM\Column(length: 10, enumType: ArtifactType::class)]
    private ArtifactType $type;

    #[ORM\Column(length: 255)]
    private string $title;

    // an artifact nobody classified is private, like a fact
    #[ORM\Column(length: 10, enumType: PrivacyLevel::class)]
    private PrivacyLevel $privacy;

    // made in a temporary conversation: seen nowhere else and purged with it
    #[ORM\Column(options: ['default' => false])]
    private bool $temporary;

    #[ORM\Column]
    private int $currentVersion = 0;

    // the user edited it by hand and the assistant of its conversation has not been told yet
    #[ORM\Column(options: ['default' => false])]
    private bool $userEditPending = false;

    // every kept version, which is what the storage quota counts
    #[ORM\Column]
    private int $byteSize = 0;

    #[ORM\Column]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column]
    private \DateTimeImmutable $updatedAt;

    // the type of the file an upload keeps beside its text; null for everything written here
    #[ORM\Column(length: 120, nullable: true)]
    private ?string $fileMime = null;

    // the text of the file went past what an upload may hold: the source is its beginning only
    #[ORM\Column(options: ['default' => false])]
    private bool $fileTruncated = false;

    /** @var Collection<int, ArtifactVersion> */
    #[ORM\OneToMany(targetEntity: ArtifactVersion::class, mappedBy: 'artifact', cascade: ['persist', 'remove'], fetch: 'EXTRA_LAZY')]
    #[ORM\OrderBy(['number' => 'ASC'])]
    private Collection $versions;

    /**
     * The current source cut into pieces, which is what the search reads.
     *
     * @var Collection<int, ArtifactPassage>
     */
    #[ORM\OneToMany(targetEntity: ArtifactPassage::class, mappedBy: 'artifact', cascade: ['persist'], orphanRemoval: true, fetch: 'EXTRA_LAZY')]
    #[ORM\OrderBy(['position' => 'ASC'])]
    private Collection $passages;

    public function __construct(User $owner, ArtifactType $type, string $title, PrivacyLevel $privacy = PrivacyLevel::PRIVATE, ?Conversation $conversation = null)
    {
        $this->uuid = Uuid::v7();
        $this->owner = $owner;
        $this->type = $type;
        $this->privacy = $privacy;
        $this->conversation = $conversation;
        $this->project = $conversation?->getProject();
        $this->temporary = true === $conversation?->isTemporary();
        $this->createdAt = $this->updatedAt = new \DateTimeImmutable();
        $this->versions = new ArrayCollection();
        $this->passages = new ArrayCollection();
        $this->setTitle($title);
    }

    /**
     * A document the user imported, in a project or not. The bytes of the file count with those of its text.
     */
    public static function imported(User $owner, string $filename, string $mime, int $fileBytes, bool $truncated, ?Project $project = null): self
    {
        $artifact = new self($owner, ArtifactType::UPLOAD, $filename);
        $artifact->project = $project;
        $artifact->fileMime = $mime;
        $artifact->fileTruncated = $truncated;
        $artifact->byteSize = $fileBytes;

        return $artifact;
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getUuid(): Uuid
    {
        return $this->uuid;
    }

    public function getOwner(): User
    {
        return $this->owner;
    }

    public function getConversation(): ?Conversation
    {
        return $this->conversation;
    }

    public function getProject(): ?Project
    {
        return $this->project;
    }

    public function getType(): ArtifactType
    {
        return $this->type;
    }

    public function getTitle(): string
    {
        return $this->title;
    }

    public function setTitle(string $title): static
    {
        $title = trim((string) preg_replace('/\s+/u', ' ', $title));
        $this->title = '' === $title ? 'Untitled' : mb_substr($title, 0, self::MAX_TITLE_LENGTH);

        return $this;
    }

    public function getPrivacy(): PrivacyLevel
    {
        return $this->privacy;
    }

    public function setPrivacy(PrivacyLevel $privacy): static
    {
        $this->privacy = $privacy;

        return $this;
    }

    public function isTemporary(): bool
    {
        return $this->temporary;
    }

    public function getCurrentVersion(): int
    {
        return $this->currentVersion;
    }

    public function getByteSize(): int
    {
        return $this->byteSize;
    }

    public function getFileMime(): ?string
    {
        return $this->fileMime;
    }

    public function isFileTruncated(): bool
    {
        return $this->fileTruncated;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function getUpdatedAt(): \DateTimeImmutable
    {
        return $this->updatedAt;
    }

    /**
     * @return Collection<int, ArtifactVersion>
     */
    public function getVersions(): Collection
    {
        return $this->versions;
    }

    public function hasUserEditPending(): bool
    {
        return $this->userEditPending;
    }

    public function userEditAnnounced(): void
    {
        $this->userEditPending = false;
    }

    public function addVersion(ArtifactVersion $version): void
    {
        $this->versions->add($version);
        $this->currentVersion = $version->getNumber();
        // whoever writes last decides: an assistant version means it has read what was there
        $this->userEditPending = ArtifactAuthor::USER === $version->getAuthor();
        $this->byteSize += $version->getByteSize();
        $this->updatedAt = new \DateTimeImmutable();
    }

    /**
     * @return Collection<int, ArtifactPassage>
     */
    public function getPassages(): Collection
    {
        return $this->passages;
    }

    /**
     * @param list<array{offset: int, content: string}> $passages
     */
    public function index(array $passages): void
    {
        $this->passages->clear();
        foreach ($passages as $position => $passage) {
            $this->passages->add(new ArtifactPassage($this, $position, $passage['offset'], $passage['content']));
        }
    }

    // a pruned version gives its bytes back
    public function release(int $bytes): void
    {
        $this->byteSize = max(0, $this->byteSize - $bytes);
    }
}

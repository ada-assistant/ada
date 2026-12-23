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

use App\Enum\MediaKind;
use App\Repository\GeneratedMediaRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Uid\Uuid;

/**
 * An image, a sound, a video or a file the assistant made in a conversation, kept in its owner's library. The
 * bytes live on disk (see App\Media\GeneratedMediaStorage), this row only says whose they are.
 */
#[ORM\Entity(repositoryClass: GeneratedMediaRepository::class)]
#[ORM\Index(columns: ['conversation_id'])]
class GeneratedMedia implements OwnedInterface
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\Column(type: UuidType::NAME, unique: true)]
    private Uuid $uuid;

    #[ORM\ManyToOne(targetEntity: User::class, inversedBy: 'media')]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private ?User $owner = null;

    // where it was made: the file stays in its owner's library once the conversation is gone
    #[ORM\ManyToOne(targetEntity: Conversation::class)]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?Conversation $conversation = null;

    // made in a temporary conversation: listed nowhere and purged with it
    #[ORM\Column(options: ['default' => false])]
    private bool $temporary;

    #[ORM\Column(length: 10, enumType: MediaKind::class)]
    private MediaKind $kind;

    #[ORM\Column(length: 255)]
    private string $mimeType;

    #[ORM\Column]
    private int $byteSize;

    #[ORM\Column(type: Types::TEXT)]
    private string $prompt;

    #[ORM\Column(length: 255)]
    private string $model;

    #[ORM\Column(length: 255, nullable: true)]
    private ?string $filename;

    #[ORM\Column]
    private \DateTimeImmutable $createdAt;

    public function __construct(User $owner, Conversation $conversation, MediaKind $kind, string $mimeType, int $byteSize, string $prompt, string $model, ?string $filename = null)
    {
        $this->uuid = Uuid::v7();
        $this->owner = $owner;
        $this->conversation = $conversation;
        $this->temporary = $conversation->isTemporary();
        $this->kind = $kind;
        $this->mimeType = $mimeType;
        $this->byteSize = $byteSize;
        $this->prompt = $prompt;
        $this->model = $model;
        $this->filename = $filename;
        $this->createdAt = new \DateTimeImmutable();
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getUuid(): Uuid
    {
        return $this->uuid;
    }

    public function getOwner(): ?User
    {
        return $this->owner;
    }

    public function getConversation(): ?Conversation
    {
        return $this->conversation;
    }

    public function isTemporary(): bool
    {
        return $this->temporary;
    }

    public function getKind(): MediaKind
    {
        return $this->kind;
    }

    public function getMimeType(): string
    {
        return $this->mimeType;
    }

    public function getByteSize(): int
    {
        return $this->byteSize;
    }

    public function getPrompt(): string
    {
        return $this->prompt;
    }

    public function getModel(): string
    {
        return $this->model;
    }

    public function getFilename(): ?string
    {
        return $this->filename;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }
}

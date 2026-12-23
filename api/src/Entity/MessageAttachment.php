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

use App\Enum\AttachmentKind;
use App\Repository\MessageAttachmentRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Uid\Uuid;

/**
 * A file the user attached to one of their messages. The bytes live on disk (see
 * App\Attachment\AttachmentStorage); a document's text is extracted once, at upload, and kept here so a
 * turn never parses the file again.
 */
#[ORM\Entity(repositoryClass: MessageAttachmentRepository::class)]
class MessageAttachment implements OwnedInterface
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\Column(type: UuidType::NAME, unique: true)]
    private Uuid $uuid;

    #[ORM\ManyToOne(targetEntity: User::class)]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private ?User $owner = null;

    #[ORM\ManyToOne(targetEntity: ChatMessage::class, inversedBy: 'attachments')]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private ?ChatMessage $message = null;

    #[ORM\Column(length: 10, enumType: AttachmentKind::class)]
    private AttachmentKind $kind;

    #[ORM\Column(length: 100)]
    private string $mimeType;

    #[ORM\Column]
    private int $byteSize;

    #[ORM\Column(length: 255)]
    private string $filename;

    #[ORM\Column(type: Types::TEXT, nullable: true)]
    private ?string $extractedText = null;

    #[ORM\Column(options: ['default' => false])]
    private bool $extractionTruncated = false;

    #[ORM\Column]
    private \DateTimeImmutable $createdAt;

    public function __construct(User $owner, ChatMessage $message, AttachmentKind $kind, string $mimeType, int $byteSize, string $filename)
    {
        $this->uuid = Uuid::v7();
        $this->owner = $owner;
        $this->message = $message;
        $this->kind = $kind;
        $this->mimeType = $mimeType;
        $this->byteSize = $byteSize;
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

    public function getMessage(): ?ChatMessage
    {
        return $this->message;
    }

    public function getKind(): AttachmentKind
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

    public function getFilename(): string
    {
        return $this->filename;
    }

    public function getExtractedText(): ?string
    {
        return $this->extractedText;
    }

    public function isExtractionTruncated(): bool
    {
        return $this->extractionTruncated;
    }

    public function setExtraction(?string $text, bool $truncated): static
    {
        $this->extractedText = $text;
        $this->extractionTruncated = $truncated;

        return $this;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }
}

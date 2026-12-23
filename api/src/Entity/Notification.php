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

use App\Enum\NotificationImportance;
use App\Enum\NotificationKind;
use App\Repository\NotificationRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * One line of the inbox: what NotificationDispatcher told the owner, kept after the push is gone.
 */
#[ORM\Entity(repositoryClass: NotificationRepository::class)]
#[ORM\Index(name: 'idx_notification_owner_read_created', columns: ['owner_id', 'read_at', 'created_at'])]
class Notification implements OwnedInterface
{
    public const int TITLE_LENGTH = 255;

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne(targetEntity: User::class)]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private User $owner;

    // reading the conversation reads the notification, and the other way round
    #[ORM\ManyToOne(targetEntity: Conversation::class)]
    #[ORM\JoinColumn(nullable: true, onDelete: 'CASCADE')]
    private ?Conversation $conversation;

    #[ORM\Column(length: 20, enumType: NotificationKind::class)]
    private NotificationKind $kind;

    #[ORM\Column(length: self::TITLE_LENGTH)]
    private string $title;

    #[ORM\Column(type: Types::TEXT, nullable: true)]
    private ?string $body;

    // a path inside the SPA, never an absolute URL
    #[ORM\Column(length: 255, nullable: true)]
    private ?string $url;

    #[ORM\Column(length: 10, enumType: NotificationImportance::class)]
    private NotificationImportance $importance;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $readAt = null;

    #[ORM\Column]
    private \DateTimeImmutable $createdAt;

    public function __construct(
        User $owner,
        NotificationKind $kind,
        string $title,
        ?string $body = null,
        ?string $url = null,
        NotificationImportance $importance = NotificationImportance::MEDIUM,
        ?Conversation $conversation = null,
    ) {
        $this->owner = $owner;
        $this->kind = $kind;
        $this->title = mb_substr($title, 0, self::TITLE_LENGTH);
        $this->body = $body;
        $this->url = $url;
        $this->importance = $importance;
        $this->conversation = $conversation;
        $this->createdAt = new \DateTimeImmutable();
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getOwner(): User
    {
        return $this->owner;
    }

    public function getConversation(): ?Conversation
    {
        return $this->conversation;
    }

    public function getKind(): NotificationKind
    {
        return $this->kind;
    }

    public function getTitle(): string
    {
        return $this->title;
    }

    public function getBody(): ?string
    {
        return $this->body;
    }

    public function getUrl(): ?string
    {
        return $this->url;
    }

    public function getImportance(): NotificationImportance
    {
        return $this->importance;
    }

    public function getReadAt(): ?\DateTimeImmutable
    {
        return $this->readAt;
    }

    public function isRead(): bool
    {
        return null !== $this->readAt;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }
}

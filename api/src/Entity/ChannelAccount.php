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

use App\Repository\ChannelAccountRepository;
use Doctrine\ORM\Mapping as ORM;

/**
 * Someone's account on a messaging app, linked to their Ada account: what makes a message written
 * there a message of that person. One external account belongs to one person only.
 */
#[ORM\Entity(repositoryClass: ChannelAccountRepository::class)]
#[ORM\UniqueConstraint(columns: ['channel', 'external_user_id'])]
class ChannelAccount
{
    public const int DISPLAY_NAME_MAX_LENGTH = 80;

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne(targetEntity: User::class)]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private User $user;

    #[ORM\Column(length: 32)]
    private string $channel;

    #[ORM\Column(length: 191)]
    private string $externalUserId;

    // shown in the profile only: never used to recognize anyone
    #[ORM\Column(length: self::DISPLAY_NAME_MAX_LENGTH)]
    private string $displayName;

    #[ORM\Column]
    private \DateTimeImmutable $linkedAt;

    // whether what lands in the inbox is also said there, in private
    #[ORM\Column(options: ['default' => false])]
    private bool $notifications = false;

    public function __construct(User $user, string $channel, string $externalUserId, string $displayName = '', \DateTimeImmutable $now = new \DateTimeImmutable())
    {
        $this->user = $user;
        $this->channel = $channel;
        $this->externalUserId = $externalUserId;
        $this->displayName = mb_substr(trim((string) preg_replace('/[\p{C}\s]+/u', ' ', $displayName)), 0, self::DISPLAY_NAME_MAX_LENGTH);
        $this->linkedAt = $now;
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getUser(): User
    {
        return $this->user;
    }

    public function getChannel(): string
    {
        return $this->channel;
    }

    public function getExternalUserId(): string
    {
        return $this->externalUserId;
    }

    public function getDisplayName(): string
    {
        return $this->displayName;
    }

    public function getLinkedAt(): \DateTimeImmutable
    {
        return $this->linkedAt;
    }

    public function receivesNotifications(): bool
    {
        return $this->notifications;
    }

    public function setNotifications(bool $notifications): static
    {
        $this->notifications = $notifications;

        return $this;
    }
}

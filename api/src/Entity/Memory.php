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

use App\Entity\Trait\TimestampableTrait;
use App\Enum\MemorySource;
use App\Enum\PrivacyLevel;
use App\Repository\MemoryRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * A raw fact recorded by memory_save, waiting to be absorbed into a MemoryTheme. This is an inbox,
 * not an archive: the nightly consolidation folds these rows into themes and deletes them.
 */
#[ORM\Entity(repositoryClass: MemoryRepository::class)]
#[ORM\HasLifecycleCallbacks]
#[ORM\Index(columns: ['owner_id', 'created_at'])]
class Memory implements OwnedInterface
{
    use TimestampableTrait;

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne(targetEntity: User::class, inversedBy: 'memories')]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private ?User $owner = null;

    #[ORM\Column(type: Types::TEXT)]
    private ?string $content = null;

    // classifies the fact this inbox row will become once consolidated — fail-closed default
    // (an unclassified souvenir is PRIVATE), the mirror image of an unrecognised model (PUBLIC):
    // see App\Enum\PrivacyLevel's docblock for why the two directions differ
    #[ORM\Column(length: 10, enumType: PrivacyLevel::class, options: ['default' => 'private'])]
    private PrivacyLevel $privacy = PrivacyLevel::PRIVATE;

    // the subject the extraction labelled the fact with, null for a fact typed or saved without one
    #[ORM\Column(length: 100, nullable: true)]
    private ?string $topic = null;

    // the day the user said it — never the day it was filed, which a backlog run makes the same for
    // months of history. It is what proves a subject kept coming back, without tying a fact to a
    // conversation that may be deleted; null for a fact typed by hand
    #[ORM\Column(type: Types::DATE_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $observedAt = null;

    // where the souvenir came from, so a conversation's own memory_save notes are not extracted again
    #[ORM\Column(length: 10, enumType: MemorySource::class, options: ['default' => 'extracted'])]
    private MemorySource $source = MemorySource::EXTRACTED;

    // the conversation it was noted or extracted in; it never keeps one alive
    #[ORM\ManyToOne(targetEntity: Conversation::class)]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?Conversation $conversation = null;

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getOwner(): ?User
    {
        return $this->owner;
    }

    public function setOwner(User $owner): static
    {
        $this->owner = $owner;

        return $this;
    }

    public function getContent(): ?string
    {
        return $this->content;
    }

    public function setContent(string $content): static
    {
        $this->content = $content;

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

    public function getTopic(): ?string
    {
        return $this->topic;
    }

    public function setTopic(?string $topic): static
    {
        $this->topic = $topic;

        return $this;
    }

    public function getObservedAt(): ?\DateTimeImmutable
    {
        return $this->observedAt;
    }

    public function setObservedAt(?\DateTimeImmutable $observedAt): static
    {
        $this->observedAt = $observedAt;

        return $this;
    }

    public function getSource(): MemorySource
    {
        return $this->source;
    }

    public function setSource(MemorySource $source): static
    {
        $this->source = $source;

        return $this;
    }

    public function getConversation(): ?Conversation
    {
        return $this->conversation;
    }

    public function setConversation(?Conversation $conversation): static
    {
        $this->conversation = $conversation;

        return $this;
    }
}

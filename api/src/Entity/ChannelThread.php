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

use App\Channel\ThreadRef;
use App\Enum\ConversationSurface;
use App\Repository\ChannelThreadRepository;
use Doctrine\ORM\Mapping as ORM;

/**
 * The thread of a messaging app a conversation lives in. The key is the platform's (see ThreadRef);
 * where a private chat is one endless thread, each "new conversation" is one more generation of it.
 */
#[ORM\Entity(repositoryClass: ChannelThreadRepository::class)]
#[ORM\UniqueConstraint(columns: ['channel', 'thread_key', 'generation'])]
#[ORM\UniqueConstraint(columns: ['conversation_id'])]
class ChannelThread
{
    // the chat transport's redelivery timeout: a turn cannot outlive it
    public const int TURN_MAX_SECONDS = 1200;

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne(targetEntity: Conversation::class)]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private Conversation $conversation;

    #[ORM\Column(length: 32)]
    private string $channel;

    #[ORM\Column(length: 255)]
    private string $threadKey;

    #[ORM\Column]
    private int $generation;

    // the "answer coming" message of the turn in progress, replaced by the answer
    #[ORM\Column(length: 255, nullable: true)]
    private ?string $placeholderRef = null;

    // the last message of the thread already given to the model as context
    #[ORM\Column(length: 255, nullable: true)]
    private ?string $lastContextRef = null;

    // set when a message of the thread is handed to the chat workers, cleared when its turn ends
    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $turnStartedAt = null;

    // set when the person asked for a new conversation: the next message opens the next generation
    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $closedAt = null;

    public function __construct(Conversation $conversation, string $channel, string $threadKey, int $generation = 0)
    {
        $this->conversation = $conversation;
        $this->channel = $channel;
        $this->threadKey = $threadKey;
        $this->generation = $generation;
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getConversation(): Conversation
    {
        return $this->conversation;
    }

    public function getChannel(): string
    {
        return $this->channel;
    }

    public function getThreadKey(): string
    {
        return $this->threadKey;
    }

    public function getGeneration(): int
    {
        return $this->generation;
    }

    public function ref(): ThreadRef
    {
        return new ThreadRef($this->channel, $this->threadKey, ConversationSurface::SHARED !== $this->conversation->getSurface());
    }

    public function getPlaceholderRef(): ?string
    {
        return $this->placeholderRef;
    }

    public function setPlaceholderRef(?string $placeholderRef): static
    {
        $this->placeholderRef = $placeholderRef;

        return $this;
    }

    public function getLastContextRef(): ?string
    {
        return $this->lastContextRef;
    }

    public function setLastContextRef(?string $lastContextRef): static
    {
        $this->lastContextRef = $lastContextRef;

        return $this;
    }

    public function beginTurn(\DateTimeImmutable $now = new \DateTimeImmutable()): static
    {
        $this->turnStartedAt = $now;

        return $this;
    }

    public function endTurn(): static
    {
        $this->turnStartedAt = null;

        return $this;
    }

    // a turn whose end was never announced (a worker died) stops counting once it cannot be running any more
    public function isTurnRunning(\DateTimeImmutable $now = new \DateTimeImmutable()): bool
    {
        return null !== $this->turnStartedAt && $now->getTimestamp() - $this->turnStartedAt->getTimestamp() < self::TURN_MAX_SECONDS;
    }

    public function isClosed(): bool
    {
        return null !== $this->closedAt;
    }

    public function close(\DateTimeImmutable $now = new \DateTimeImmutable()): static
    {
        $this->closedAt ??= $now;

        return $this;
    }
}

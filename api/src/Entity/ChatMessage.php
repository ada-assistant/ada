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

use App\Repository\ChatMessageRepository;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity(repositoryClass: ChatMessageRepository::class)]
#[ORM\Index(columns: ['conversation_id', 'created_at'])]
class ChatMessage
{
    public const int AUTHOR_NAME_MAX_LENGTH = 80;

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne(targetEntity: Conversation::class, inversedBy: 'messages')]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private ?Conversation $conversation = null;

    #[ORM\Column(length: 20)]
    private ?string $role = null;

    #[ORM\Column(type: Types::TEXT)]
    private ?string $content = null;

    // reasoning-model "thinking" trace (Symfony AI ThinkingDelta/ThinkingComplete), shown collapsed
    #[ORM\Column(type: Types::TEXT, nullable: true)]
    private ?string $reasoning = null;

    #[ORM\Column(options: ['default' => false])]
    private bool $error = false;

    #[ORM\Column]
    private ?\DateTimeImmutable $createdAt = null;

    /**
     * @var list<array{name: string, reference: string, snippet: string, index?: int, host?: string}>|null
     */
    #[ORM\Column(type: Types::JSON, nullable: true)]
    private ?array $sources = null;

    /**
     * @var list<array{tool: string, detail: string|null, started_at: string, ended_at: string|null, ok: bool|null, sources?: list<array{type: string, id: int}>, media?: list<array{id: string, kind: string, filename?: string, size?: int}>}>|null
     */
    #[ORM\Column(type: Types::JSON, nullable: true)]
    private ?array $steps = null;

    /**
     * The tool calls of the turn and what they returned, replayed with the answer on later turns
     * (App\Ai\History\ToolRounds). Text and not JSON: the same bytes go back to the model at every
     * turn, and its size is counted by a plain LENGTH().
     */
    #[ORM\Column(type: Types::TEXT, nullable: true)]
    private ?string $toolRounds = null;

    // a line for the model only, about something that happened outside the conversation (see getModelContent())
    #[ORM\Column(type: Types::TEXT, nullable: true)]
    private ?string $modelNote = null;

    // from the start of the turn to its final answer
    #[ORM\Column(nullable: true)]
    private ?int $durationMs = null;

    // the agent tier and reasoning mode that produced an assistant row
    #[ORM\Column(length: 64, nullable: true)]
    private ?string $model = null;

    #[ORM\Column(length: 64, nullable: true)]
    private ?string $reasoningMode = null;

    // who wrote a user message where several people can (a thread of a messaging app); null everywhere else
    #[ORM\Column(length: self::AUTHOR_NAME_MAX_LENGTH, nullable: true)]
    private ?string $authorName = null;

    /**
     * Declared so the ORM removes the files of a message with it and the file cleaner hears about it.
     *
     * @var Collection<int, MessageAttachment>
     */
    #[ORM\OneToMany(targetEntity: MessageAttachment::class, mappedBy: 'message', cascade: ['remove'])]
    #[ORM\OrderBy(['id' => \SortDirection::Ascending])]
    private Collection $attachments;

    public function __construct()
    {
        $this->createdAt = new \DateTimeImmutable();
        $this->attachments = new ArrayCollection();
    }

    /**
     * @return Collection<int, MessageAttachment>
     */
    public function getAttachments(): Collection
    {
        return $this->attachments;
    }

    public function getId(): ?int
    {
        return $this->id;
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

    public function getRole(): ?string
    {
        return $this->role;
    }

    public function setRole(string $role): static
    {
        $this->role = $role;

        return $this;
    }

    public function getContent(): ?string
    {
        return $this->content;
    }

    public function getAuthorName(): ?string
    {
        return $this->authorName;
    }

    /**
     * The name comes from another platform and ends up in the prompt as "[Name] ": it is kept on
     * one line and without the brackets that would let it close its own label and pose as someone else.
     */
    public function setAuthorName(?string $authorName): static
    {
        $clean = trim((string) preg_replace('/[\[\]\p{C}\s]+/u', ' ', $authorName ?? ''));
        $this->authorName = '' === $clean ? null : mb_substr($clean, 0, self::AUTHOR_NAME_MAX_LENGTH);

        return $this;
    }

    // what the model reads: the same bytes on the turn the message is sent and on every replay
    public function getAttributedContent(): string
    {
        return null === $this->authorName ? (string) $this->content : \sprintf('[%s] %s', $this->authorName, $this->content);
    }

    /**
     * The message as the model gets it in a turn: with what Ada adds for it alone, which the author never
     * wrote and the app never shows. Stored with the message, so a replay sends the same bytes.
     */
    public function getModelContent(): string
    {
        return null === $this->modelNote ? $this->getAttributedContent() : $this->getAttributedContent()."\n\n".$this->modelNote;
    }

    public function getModelNote(): ?string
    {
        return $this->modelNote;
    }

    public function setModelNote(?string $modelNote): static
    {
        $this->modelNote = $modelNote;

        return $this;
    }

    public function setContent(string $content): static
    {
        $this->content = $content;

        return $this;
    }

    public function getReasoning(): ?string
    {
        return $this->reasoning;
    }

    public function setReasoning(?string $reasoning): static
    {
        $this->reasoning = $reasoning;

        return $this;
    }

    public function isError(): bool
    {
        return $this->error;
    }

    public function setError(bool $error): static
    {
        $this->error = $error;

        return $this;
    }

    public function getCreatedAt(): ?\DateTimeImmutable
    {
        return $this->createdAt;
    }

    /**
     * @return list<array{name: string, reference: string, snippet: string, index?: int, host?: string}>|null
     */
    public function getSources(): ?array
    {
        return $this->sources;
    }

    /**
     * @param list<array{name: string, reference: string, snippet: string, index?: int, host?: string}>|null $sources
     */
    public function setSources(?array $sources): static
    {
        $this->sources = $sources;

        return $this;
    }

    public function getModel(): ?string
    {
        return $this->model;
    }

    public function setModel(?string $model): static
    {
        $this->model = $model;

        return $this;
    }

    public function getReasoningMode(): ?string
    {
        return $this->reasoningMode;
    }

    public function setReasoningMode(?string $reasoningMode): static
    {
        $this->reasoningMode = $reasoningMode;

        return $this;
    }

    public function getToolRounds(): ?string
    {
        return $this->toolRounds;
    }

    public function setToolRounds(?string $toolRounds): static
    {
        $this->toolRounds = $toolRounds;

        return $this;
    }

    // what the row weighs once replayed: its text and its tool rounds
    public function replayLength(): int
    {
        return mb_strlen((string) $this->content) + mb_strlen((string) $this->toolRounds);
    }

    /**
     * @return list<array{tool: string, detail: string|null, started_at: string, ended_at: string|null, ok: bool|null, sources?: list<array{type: string, id: int}>, media?: list<array{id: string, kind: string, filename?: string, size?: int}>}>|null
     */
    public function getSteps(): ?array
    {
        return $this->steps;
    }

    /**
     * @param list<array{tool: string, detail: string|null, started_at: string, ended_at: string|null, ok: bool|null, sources?: list<array{type: string, id: int}>, media?: list<array{id: string, kind: string, filename?: string, size?: int}>}>|null $steps
     */
    public function setSteps(?array $steps): static
    {
        $this->steps = $steps;

        return $this;
    }

    public function getDurationMs(): ?int
    {
        return $this->durationMs;
    }

    public function setDurationMs(?int $durationMs): static
    {
        $this->durationMs = $durationMs;

        return $this;
    }
}

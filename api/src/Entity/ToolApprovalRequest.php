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

use App\Enum\ApprovalStatus;
use App\Repository\ToolApprovalRequestRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity(repositoryClass: ToolApprovalRequestRepository::class)]
#[ORM\HasLifecycleCallbacks]
#[ORM\Index(columns: ['conversation_id', 'tool_name', 'status'], name: 'idx_tool_approval_conv_tool_status')]
class ToolApprovalRequest
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne(targetEntity: Conversation::class)]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private ?Conversation $conversation = null;

    #[ORM\Column(length: 100)]
    private string $toolName = '';

    #[ORM\Column(length: 255)]
    private string $toolLabel = '';

    #[ORM\Column(type: Types::TEXT, nullable: true)]
    private ?string $argumentsSummary = null;

    /**
     * The full call arguments, always stored (web debugging benefits too) — a device's own local
     * policy (étape 05) needs to match a call back to the approval that authorized it, which the
     * truncated $argumentsSummary cannot do reliably.
     *
     * @var array<string, mixed>|null
     */
    #[ORM\Column(type: Types::JSON, nullable: true)]
    private ?array $arguments = null;

    #[ORM\Column(length: 20, enumType: ApprovalStatus::class)]
    private ApprovalStatus $status = ApprovalStatus::PENDING;

    /** standing grant for the tool in this conversation — never marked consumed */
    #[ORM\Column]
    private bool $rememberForConversation = false;

    /** one-time approval marked used after the call; irrelevant when rememberForConversation is true */
    #[ORM\Column]
    private bool $consumed = false;

    #[ORM\Column]
    private ?\DateTimeImmutable $createdAt = null;

    #[ORM\PrePersist]
    public function onPrePersist(): void
    {
        $this->createdAt = new \DateTimeImmutable();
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

    public function getToolName(): string
    {
        return $this->toolName;
    }

    public function setToolName(string $toolName): static
    {
        $this->toolName = $toolName;

        return $this;
    }

    public function getToolLabel(): string
    {
        return $this->toolLabel;
    }

    public function setToolLabel(string $toolLabel): static
    {
        $this->toolLabel = $toolLabel;

        return $this;
    }

    public function getArgumentsSummary(): ?string
    {
        return $this->argumentsSummary;
    }

    public function setArgumentsSummary(?string $argumentsSummary): static
    {
        $this->argumentsSummary = $argumentsSummary;

        return $this;
    }

    /** @return array<string, mixed>|null */
    public function getArguments(): ?array
    {
        return $this->arguments;
    }

    /** @param array<string, mixed>|null $arguments */
    public function setArguments(?array $arguments): static
    {
        $this->arguments = $arguments;

        return $this;
    }

    public function getStatus(): ApprovalStatus
    {
        return $this->status;
    }

    public function setStatus(ApprovalStatus $status): static
    {
        $this->status = $status;

        return $this;
    }

    public function isRememberForConversation(): bool
    {
        return $this->rememberForConversation;
    }

    public function setRememberForConversation(bool $rememberForConversation): static
    {
        $this->rememberForConversation = $rememberForConversation;

        return $this;
    }

    public function isConsumed(): bool
    {
        return $this->consumed;
    }

    public function setConsumed(bool $consumed): static
    {
        $this->consumed = $consumed;

        return $this;
    }

    public function getCreatedAt(): ?\DateTimeImmutable
    {
        return $this->createdAt;
    }
}

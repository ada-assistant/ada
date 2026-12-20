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

use App\Doctrine\Type\EncryptedStringType;
use App\Enum\PrivacyLevel;
use App\Enum\ScheduledTaskRunStatus;
use App\Enum\TaskTrigger;
use App\Repository\ScheduledTaskRunRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity(repositoryClass: ScheduledTaskRunRepository::class)]
#[ORM\Index(columns: ['task_id', 'started_at'])]
// dedupes a re-delivery of the same scheduled occurrence (see RunScheduledTaskHandler);
// manual "run now" dispatches leave scheduledFor null, which never collides in a unique index
#[ORM\UniqueConstraint(columns: ['task_id', 'scheduled_for'])]
class ScheduledTaskRun
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne(targetEntity: ScheduledTask::class)]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private ?ScheduledTask $task = null;

    #[ORM\Column(enumType: ScheduledTaskRunStatus::class)]
    private ScheduledTaskRunStatus $status = ScheduledTaskRunStatus::RUNNING;

    #[ORM\Column]
    private \DateTimeImmutable $startedAt;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $finishedAt = null;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $scheduledFor = null;

    #[ORM\Column(type: Types::TEXT, nullable: true)]
    private ?string $errorMessage = null;

    #[ORM\Column(type: Types::TEXT, nullable: true)]
    private ?string $output = null;

    // null for a manual "run now"
    #[ORM\Column(nullable: true, enumType: TaskTrigger::class)]
    private ?TaskTrigger $triggerType = null;

    // what set the run off (article titles, an event, a webhook body): third-party content
    #[ORM\Column(type: EncryptedStringType::NAME, nullable: true)]
    private ?string $triggerPayload = null;

    #[ORM\ManyToOne(targetEntity: Conversation::class)]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?Conversation $conversation = null;

    // the bubble this run wrote (its answer or its error); null for a run from before the link existed
    #[ORM\ManyToOne(targetEntity: ChatMessage::class)]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?ChatMessage $message = null;

    // the privacy of the tier that ran it; null (before it was recorded) reads as private, the cautious side
    #[ORM\Column(nullable: true, enumType: PrivacyLevel::class)]
    private ?PrivacyLevel $privacy = null;

    /**
     * What the turn did, kept for a run that wrote no bubble so that its silence can be explained.
     *
     * @var list<array<string, mixed>>|null
     */
    #[ORM\Column(type: Types::JSON, nullable: true)]
    private ?array $steps = null;

    public function __construct()
    {
        $this->startedAt = new \DateTimeImmutable();
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getTask(): ?ScheduledTask
    {
        return $this->task;
    }

    public function setTask(ScheduledTask $task): static
    {
        $this->task = $task;

        return $this;
    }

    public function getStatus(): ScheduledTaskRunStatus
    {
        return $this->status;
    }

    public function setStatus(ScheduledTaskRunStatus $status): static
    {
        $this->status = $status;

        return $this;
    }

    public function getStartedAt(): \DateTimeImmutable
    {
        return $this->startedAt;
    }

    public function setStartedAt(\DateTimeImmutable $startedAt): static
    {
        $this->startedAt = $startedAt;

        return $this;
    }

    public function getFinishedAt(): ?\DateTimeImmutable
    {
        return $this->finishedAt;
    }

    public function setFinishedAt(?\DateTimeImmutable $finishedAt): static
    {
        $this->finishedAt = $finishedAt;

        return $this;
    }

    public function getScheduledFor(): ?\DateTimeImmutable
    {
        return $this->scheduledFor;
    }

    public function setScheduledFor(?\DateTimeImmutable $scheduledFor): static
    {
        $this->scheduledFor = $scheduledFor;

        return $this;
    }

    public function getErrorMessage(): ?string
    {
        return $this->errorMessage;
    }

    public function setErrorMessage(?string $errorMessage): static
    {
        if (null !== $errorMessage && \strlen($errorMessage) > 2000) {
            $errorMessage = substr($errorMessage, 0, 2000).'…';
        }

        $this->errorMessage = $errorMessage;

        return $this;
    }

    public function getOutput(): ?string
    {
        return $this->output;
    }

    public function setOutput(?string $output): static
    {
        $this->output = $output;

        return $this;
    }

    public function getTriggerType(): ?TaskTrigger
    {
        return $this->triggerType;
    }

    public function setTriggerType(?TaskTrigger $triggerType): static
    {
        $this->triggerType = $triggerType;

        return $this;
    }

    public function getTriggerPayload(): ?string
    {
        return $this->triggerPayload;
    }

    public function setTriggerPayload(?string $triggerPayload): static
    {
        $this->triggerPayload = $triggerPayload;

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

    public function getMessage(): ?ChatMessage
    {
        return $this->message;
    }

    public function setMessage(?ChatMessage $message): static
    {
        $this->message = $message;

        return $this;
    }

    public function getPrivacy(): ?PrivacyLevel
    {
        return $this->privacy;
    }

    public function setPrivacy(?PrivacyLevel $privacy): static
    {
        $this->privacy = $privacy;

        return $this;
    }

    /**
     * @return list<array<string, mixed>>|null
     */
    public function getSteps(): ?array
    {
        return $this->steps;
    }

    /**
     * @param list<array<string, mixed>>|null $steps
     */
    public function setSteps(?array $steps): static
    {
        $this->steps = $steps;

        return $this;
    }

    public function markSilent(\DateTimeImmutable $at, string $reason): static
    {
        $this->status = ScheduledTaskRunStatus::SILENT;
        $this->finishedAt = $at;
        $this->output = $reason;

        return $this;
    }

    public function markSuccess(\DateTimeImmutable $at): static
    {
        $this->status = ScheduledTaskRunStatus::SUCCESS;
        $this->finishedAt = $at;

        return $this;
    }

    public function markFailure(\DateTimeImmutable $at, ?string $errorMessage): static
    {
        $this->status = ScheduledTaskRunStatus::FAILURE;
        $this->finishedAt = $at;
        $this->setErrorMessage($errorMessage);

        return $this;
    }

    public function getDurationMs(): ?int
    {
        if (null === $this->finishedAt) {
            return null;
        }

        return (int) round(((float) $this->finishedAt->format('U.u') - (float) $this->startedAt->format('U.u')) * 1000);
    }
}
